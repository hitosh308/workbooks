<?php
declare(strict_types=1);

use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Admin\AnnouncementManagement;
use App\Service\Admin\CertificationManagement;
use App\Service\Admin\SourcePublicLink;
use App\Service\Deletion\MemberAdmission;
use App\Service\MaterialImages;
use App\Service\Practice\GuestStore;
use App\Service\Practice\OperationContext;
// Run only against the fixture-owned socket prepared by the isolated MySQL runner.
use App\Service\Release\GuestBackupRecord;
use App\Service\Release\GuestDatabase;
use App\Service\Release\GuestDataInventory;
use App\Service\Release\GuestInvalidation;
use App\Service\Release\GuestRestoreSql;
use App\Service\Release\GuestSchema;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Middleware\CsrfProtectionMiddleware;
use Cake\Utility\Security;
use Migrations\Migrations;

require 'vendor/autoload.php';
require 'config/bootstrap.php';
$source = ConnectionManager::get('default');
$socket = (string)getenv('DEV004_MYSQL_SOCKET');
if (
    !$source instanceof Connection || !MemberAdmission::isolatedDatabase($source)
    || !preg_match('~\A/tmp/guest03-[A-Za-z0-9.-]+/socket/mysql\.sock\z~', $socket)
) {
    exit(1);
}
$writer = $source->getWriteDriver();
if (!$writer instanceof Mysql || (int)$writer->execute('SELECT @@skip_networking')->fetchColumn(0) !== 1) {
    exit(1);
}
$work = (string)getenv('GUEST03_WORK');
if (realpath($work) !== $work || dirname($work) !== dirname($socket, 2) || !is_dir($work)) {
    exit(1);
}
$require = static function (bool $condition, string $case): void {
    if (!$condition) {
        throw new RuntimeException($case);
    }
};
$deny = static function (Closure $operation, string $case): void {
    try {
        $operation();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException($case);
};
umask(0077);
try {
    $version = $writer->execute('SELECT VERSION()')->fetchColumn(0);
    $mode = $argv[1];
    $targets = [16 => 20261206000006, 17 => 20261208000001, 18 => 20261211000001, 19 => 20261213000001,
        20 => 20261215000001, 21 => 20261216000001, 22 => 20261217000001, 23 => 20261217000002, 24 => 20261221000001];
    if ($mode === 'migrate-source') {
        $generation = (int)($argv[2] ?? 0);
        $require(isset($targets[$generation]), 'known source generation');
        $require((new Migrations())->migrate(['target' => $targets[$generation]]), 'fixture legacy migration');
        GuestSchema::verify($writer, $version, expectedGeneration: $generation);

        return;
    }
    if ($mode === 'capture') {
        $grants = file("$work/shared-grants.txt", FILE_IGNORE_NEW_LINES);
        $require($grants !== false, 'shared grant fixture unavailable');
        sort($grants, SORT_STRING);
        $profile = [
            'database' => GuestDatabase::RESTORE, 'user' => GuestDatabase::RESTORE,
            'account' => GuestDatabase::RESTORE . '@%', 'host' => 'mysql3120.db.sakura.ne.jp',
            'uuid' => 'a8cb78c3-e172-11f1-a547-5254008f6afc',
            'allow_unescaped_grant' => 'yes', 'grants' => hash('sha256', implode("\n", $grants) . "\n"),
        ];
        GuestDatabase::verifyGrants($profile, $grants, false);
        $deny(
            static fn() => GuestDatabase::verifyGrants(['allow_unescaped_grant' => 'no'] + $profile, $grants, false),
            'unapproved shared grant accepted',
        );
        echo "MySQL $version. Shared restore GRANT and live/staging access refusal PASS.\n";
        $migrate = new Migrations();
        $require($migrate->migrate(['target' => $targets[18]]), 'fixture AUT migration');
        GuestSchema::verify($writer, $version, expectedGeneration: 18);
        $seen = [];
        foreach ([0, 10000, 50000] as $size) {
            if ($size > 0) {
                $last = $seen[array_key_last($seen)][0];
                $writer->execute("INSERT INTO admin_audit_logs(action,result,created)
                    WITH RECURSIVE t(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM t WHERE n < 100)
                    SELECT 'login','OK',UTC_TIMESTAMP(6) FROM t a CROSS JOIN t b WHERE (a.n-1)*100+b.n <= ?", [$size - $last]);
                for ($rows = $last + 10000; $rows < $size; $rows += 10000) {
                    $writer->execute("INSERT INTO admin_audit_logs(action,result,created)
                        SELECT 'login','OK',UTC_TIMESTAMP(6) FROM admin_audit_logs LIMIT 10000");
                }
            }
            $timings = [];
            for ($n = 0; $n < 21; $n++) {
                $start = hrtime(true);
                GuestDataInventory::check($writer, history: false);
                $timings[] = (hrtime(true) - $start) / 1e6;
            }
            sort($timings);
            $seen[] = [$size, round($timings[10], 3), round($timings[19], 3)];
        }
        $writer->execute("INSERT INTO certifications(id,code,name,status,created,modified)
            VALUES (1,'aut-fixture','Fixture','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO exam_versions(id,certification_id,code,name,status,created,modified)
            VALUES (1,1,'aut-exam','Fixture','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO knowledge_items(id,code,name,status,created,modified)
            VALUES (1,'aut-knowledge','Fixture','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO questions(id,certification_id,code,status,created,modified)
            VALUES (1,1,'aut-question','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO question_versions(id,question_id,version_no,knowledge_item_id,question_type,
            body,explanation,difficulty,shuffle_enabled,status,content_hash,created,modified)
            VALUES (1,1,1,1,'SINGLE','Fixture','Fixture','BASIC',0,'DRAFT',UNHEX(REPEAT('b1',32)),
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO exam_questions(id,exam_version_id,question_id,question_version_id,status,
            sort_order,created,modified) VALUES (1,1,1,1,'DRAFT',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute(
            "INSERT INTO aut_registration_results (id,package_id,request_id,zip_sha256,status,actor,
            processed_at,duration_ms,result,reviews,evidence)
            VALUES (1,'92ebdc42-adc0-4b3c-b800-a2bbe93ebe37','RESTORE-FIXTURE',UNHEX(REPEAT('a1',32)),
                'REGISTERED','content-drive',UTC_TIMESTAMP(6),12,JSON_OBJECT('environment','production'),?,?)",
            ['{"format":"aut-reviews-1"}', '{"format":"aut-evidence-1"}'],
        );
        $writer->execute("INSERT INTO aut_preregistration_reviews (result_id,question_version_id,exam_question_id,
            production_id,production_revision,registered_version_hash,registered_scope_hash)
            VALUES (1,1,1,'PRODUCTION-1',1,UNHEX(REPEAT('b1',32)),UNHEX(REPEAT('c1',32)))");
        $writer->execute('DELETE FROM admin_audit_logs');
        $writer->execute("INSERT INTO admins(login_id,password_hash,role,status,created,modified)
            VALUES ('fixture_owner',?,'OWNER','ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [
                password_hash('Local fixture password only!', PASSWORD_BCRYPT),
            ]);
        $writer->execute("INSERT INTO admin_audit_logs(admin_id,action,result,details,created)
            VALUES (1,'init','OK',?,UTC_TIMESTAMP(6))", [json_encode(['note' => "\\'\n閉鎖確認"], JSON_THROW_ON_ERROR)]);
        $writer->execute("INSERT INTO admin_sessions(admin_id,token_hash,authenticated_at,last_accessed_at,expires_at,created,modified)
            VALUES (1,UNHEX(REPEAT('A1',32)),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)+INTERVAL 1 HOUR,
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO materials(id,code,material_type,title,status,created,modified)
            VALUES (1,'legacy-book','WORKBOOK','Fixture', 'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute('INSERT INTO material_exam_versions(material_id,exam_version_id,sort_order) VALUES (1,1,42)');
        $writer->execute(
            "INSERT INTO material_links(material_id,provider,affiliate_url,affiliate_html,status,created,modified)
            VALUES (1,'rakuten','https://example.invalid/book',?,'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",
            ['<a href="https://example.invalid/book">fixture</a>'],
        );
        mkdir("$work/public");
        mkdir("$work/media");
        mkdir("$work/policies");
        $name = hash('sha256', 'Fixture policy');
        file_put_contents("$work/policies/$name.txt", 'Fixture policy');
        $writer->execute("INSERT INTO policy_versions(policy_type,version_no,effective_from,requires_reconsent,content_hash,created,modified)
            VALUES ('TERMS','fixture',UTC_TIMESTAMP(6),0,UNHEX(?),UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$name]);
        file_put_contents("$work/public/fixture.png", 'Fixture asset bytes');
        file_put_contents("$work/media.json", json_encode(GuestBackupRecord::media(
            "$work/public",
            "$work/media",
            "$work/policies",
            $writer,
        ), JSON_THROW_ON_ERROR));
        printf(
            "MySQL %s. GUEST02 SQL history+existence, median/p95 ms for audit counts %s\n",
            $version,
            json_encode($seen, JSON_THROW_ON_ERROR),
        );
    } elseif ($mode === 'prepare-current') {
        $require((new Migrations())->migrate(), 'upgrade existing generation 18 rows');
        GuestSchema::verify($writer, $version);
        $require(
            (int)$writer->execute('SELECT sort_order FROM material_exam_versions')->fetchColumn(0) === 42,
            'legacy sort order',
        );
        $require($writer->execute('SELECT checked_on FROM materials')->fetch('num') === [null], 'new fields are empty');
        putenv("QUESTION_MEDIA_ROOT=$work/media");
        $png = imagecreatetruecolor(1, 1);
        $require($png !== false, 'synthetic image');
        ob_start();
        imagepng($png);
        $image = (new MaterialImages($source))->store('backup-cover', (string)ob_get_clean(), 'Cover', 'Fixture license', true);
        $writer->execute('UPDATE materials SET material_image_id=? WHERE id=1', [$image]);
        $writer->execute("INSERT INTO certification_profiles (certification_id,status,created,modified)
            VALUES (1,'PUBLISHED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO catalog_import_batches
            (id,request_uuid,certification_id,format,payload_hash,plan_hash,created_by,created)
            VALUES (1,'06bda981-cbbd-445c-9986-ab7abeb083d2',1,'certification-materials-1',
                UNHEX(REPEAT('a1',32)),UNHEX(REPEAT('b1',32)),1,UTC_TIMESTAMP(6)),
                (2,'b683ebee-d1dd-4d92-8b32-e5687d0a519f',1,'certification-catalog-1',
                UNHEX(REPEAT('a2',32)),UNHEX(REPEAT('b2',32)),1,UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO catalog_import_items
            (batch_id,item_key,kind,draft_payload,base_hash,status,modified)
            VALUES (1,'draft','MATERIAL',JSON_OBJECT('code','draft-item'),UNHEX(REPEAT('a1',32)),'DRAFT',UTC_TIMESTAMP(6))");
        $writer->execute("INSERT INTO catalog_import_items
            (batch_id,item_key,kind,draft_payload,base_hash,status,modified,decision_uuid,decided_by,decided_at,result)
            VALUES (1,'applied','PROFILE',JSON_OBJECT(),UNHEX(REPEAT('a1',32)),'APPLIED',UTC_TIMESTAMP(6),
                'c33586d1-ae91-4f9b-84c5-4482ac0669bb',1,UTC_TIMESTAMP(6),JSON_OBJECT('applied',TRUE))");
        $writer->execute("INSERT INTO categories (code,name,status,icon_key,created,modified)
            VALUES ('backup-field','Fixture field','DRAFT','it',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $fieldId = (string)$writer->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        $editor = new CertificationManagement($source);
        $admin = new AdminAuth($source);
        $password = 'Local fixture password only!';
        $token = $admin->login('fixture_owner', $password);
        $input = ['code' => 'backup-cert-editor', 'name' => 'Before edit', 'description' => '',
            'official_url' => '', 'organization' => '', 'reason' => 'correction',
            'category_ids' => [$fieldId, CertificationManagement::CATEGORY_LIST_END]];
        $id = $admin->importOperation(
            $token,
            'catalog-certification-create',
            static fn() => $editor->save(null, $input),
            password: $password,
            targetType: 'certifications',
            ownerOnly: true,
        )['id'];
        $edit = static fn(array $fields) => $admin->importOperation(
            $token,
            'catalog-certification-edit',
            static fn() => $editor->save($id, $fields),
            password: $password,
            targetType: 'certifications',
            ownerOnly: true,
        );
        try {
            $edit($input);
            throw new RuntimeException('missing revision accepted');
        } catch (AdminDenied $error) {
            $require($error->getCode() === 409, 'missing revision rejected and audited');
        }
        $edit(['name' => 'After edit', 'revision' => $editor->form($id)['revision']] + $input);
        $writer->execute("INSERT INTO sources (code,title,source_type,publisher,url,status,created,modified)
            VALUES ('backup-source','Fixture source','OFFICIAL','Fixture','https://example.invalid/internal',
                'ACTIVE',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");
        $sourceId = (int)$writer->execute('SELECT LAST_INSERT_ID()')->fetchColumn(0);
        $admin->importOperation(
            $token,
            'catalog-source-public-link',
            static fn() => SourcePublicLink::save($source, $sourceId, [
                'revision' => SourcePublicLink::read($source, $sourceId)['revision'],
                'reason' => 'rights',
                'public_url' => 'https://example.invalid/public',
                'link_conditions' => 'Entry page only',
                'link_basis' => 'Fixture permission',
            ]),
            password: $password,
            targetType: 'sources',
            ownerOnly: true,
        );
        $announcements = new AnnouncementManagement($source);
        foreach (['draft', 'publish'] as $operation) {
            $admin->importOperation(
                $token,
                'announcement-' . $operation,
                static fn() => $announcements->apply($operation, '', [
                    'title' => ucfirst($operation), 'category' => 'catalog', 'body' => "First line\nSecond line",
                    'starts_at' => '2030-12-17T09:00', 'related_url' => '/certifications',
                ]),
                password: $operation === 'publish' ? $password : null,
                targetType: 'announcements',
                ownerOnly: $operation === 'publish',
            );
        }
        GuestDataInventory::check($writer);
        file_put_contents("$work/media.json", json_encode(GuestBackupRecord::media(
            "$work/public",
            "$work/media",
            "$work/policies",
            $writer,
        ), JSON_THROW_ON_ERROR));
    } elseif ($mode === 'restore' || $mode === 'verify-legacy') {
        $db = new Connection([
            'driver' => Mysql::class, 'unix_socket' => $socket, 'host' => 'localhost', 'database' => GuestDatabase::RESTORE,
            'username' => GuestDatabase::RESTORE, 'password' => getenv('GUEST03_RESTORE_PASSWORD'),
            'timezone' => '+00:00', 'encoding' => 'utf8mb4',
        ]);
        $restore = $db->getWriteDriver();
        $require($restore instanceof Mysql, 'fixture restore connection');
        if ($mode === 'verify-legacy') {
            $generation = (int)($argv[2] ?? 0);
            $require(isset($targets[$generation]), 'known legacy snapshot generation');
            $dump = "$work/database-$generation.sql";
            $deny(static fn() => GuestRestoreSql::inspect($dump, GuestDataInventory::LATEST_GENERATION), 'legacy dump was accepted as current');
            GuestRestoreSql::import($restore, $dump, $generation);
            GuestSchema::verify($restore, $version, expectedGeneration: $generation);
            GuestDataInventory::check($restore, history: false);
            ConnectionManager::setConfig('guest03_legacy_restore', ['className' => Connection::class] + $db->config());
            $require((new Migrations())->migrate(['connection' => 'guest03_legacy_restore']), 'legacy forward migration');
            GuestSchema::verify($restore, $version);
            if ($generation === 18) {
                $require($restore->execute('SELECT affiliate_html FROM material_links')->fetchColumn(0)
                    === '<a href="https://example.invalid/book">fixture</a>', 'legacy official HTML preserved');
            }
            echo "MySQL $version. Generation $generation restored exactly, then migrated to generation "
                . GuestDataInventory::LATEST_GENERATION . " PASS.\n";

            return;
        }
        $root = (string)getenv('GUEST03_READBACK');
        $dump = "$root/database.sql";
        $altered = "$work/altered.sql";
        file_put_contents($altered, file_get_contents($dump) . "USE dev004_sandbox;\n");
        $deny(static fn() => GuestRestoreSql::import($restore, $altered, GuestDataInventory::LATEST_GENERATION), 'cross-database SQL accepted');
        file_put_contents($altered, file_get_contents($dump) . "INSERT INTO `members` VALUES (1);\n");
        $deny(static fn() => GuestRestoreSql::import($restore, $altered, GuestDataInventory::LATEST_GENERATION), 'member SQL accepted');
        GuestRestoreSql::import($restore, $dump, GuestDataInventory::LATEST_GENERATION);
        $require(count(GuestSchema::verify($restore, $version)) === GuestDataInventory::LATEST_GENERATION, 'restore schema');
        $require((int)$restore->execute('SELECT COUNT(*) FROM admins')->fetchColumn(0) === 1, 'restore owners');
        $require((int)$restore->execute('SELECT COUNT(*) FROM admin_audit_logs')->fetchColumn(0) === 8, 'restore audit');
        $require(
            $restore->execute("SELECT s.url,s.public_url,s.link_conditions,s.link_basis,a.result
                FROM sources s JOIN admin_audit_logs a ON a.target_type='sources' AND a.target_id=s.id
                WHERE s.code='backup-source' AND a.action='catalog-source-public-link'")->fetch('num')
            === ['https://example.invalid/internal', 'https://example.invalid/public',
                'Entry page only', 'Fixture permission', 'OK'],
            'restore source link policy and audit',
        );
        $require(
            $restore->execute('SELECT title,body,starts_at,related_url,status FROM announcements ORDER BY id')
                ->fetchAll('num') === [
                    ['Draft', "First line\nSecond line", '2030-12-17 00:00:00', '/certifications', 'DRAFT'],
                    ['Publish', "First line\nSecond line", '2030-12-17 00:00:00', '/certifications', 'PUBLISHED'],
                ] && GuestBackupRecord::counts($restore)['announcements'] === '2',
            'restored announcement text, publication schedule, link and count',
        );
        $require($restore->execute("SELECT c.name,c.status,k.code,k.icon_key
            FROM certifications c JOIN certification_categories cc ON cc.certification_id=c.id
            JOIN categories k ON k.id=cc.category_id WHERE c.code='backup-cert-editor'")->fetch('num')
            === ['After edit', 'DRAFT', 'backup-field', 'it'], 'restore certification values and related field');
        $require($restore->execute("SELECT action,result,target_type,details->>'$.reason'
            FROM admin_audit_logs WHERE action LIKE 'catalog-certification-%' ORDER BY id")->fetchAll('num')
            === [
                ['catalog-certification-create', 'OK', 'certifications', 'correction'],
                ['catalog-certification-edit', 'DENIED', null, null],
                ['catalog-certification-edit', 'OK', 'certifications', 'correction'],
            ], 'restore certification success and denial audits');
        $require((int)$restore->execute('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(0) === 0, 'restore sessions');
        $require($restore->execute('SELECT evidence FROM aut_registration_results')->fetchColumn(0)
            === '{"format":"aut-evidence-1"}', 'restore original preregistration evidence');
        $require($restore->execute('SELECT production_id FROM aut_preregistration_reviews')->fetchColumn(0)
            === 'PRODUCTION-1', 'restore preregistration association');
        $require(GuestBackupRecord::counts($restore)['aut_registration_results'] === '1', 'registration backup count');
        GuestDataInventory::check($restore);
        $require(GuestBackupRecord::media("$root/public", "$root/media", "$root/policies", $restore, true) ===
            json_decode(file_get_contents("$root/media.json"), true, flags: JSON_THROW_ON_ERROR), 'restore media');
        $require(GuestBackupRecord::counts($restore)['catalog_import_items'] === '2', 'draft and approval counts');
        $require($restore->execute('SELECT format FROM catalog_import_batches WHERE request_uuid=?', [
            'B683EBEE-D1DD-4D92-8B32-E5687D0A519F',
        ])->fetchColumn(0) === 'certification-catalog-1', 'integrated receipt and case-insensitive lookup');
        $actualItems = $restore->execute('SELECT item_key,status,decided_by FROM catalog_import_items
            ORDER BY id')->fetchAll('num');
        $require($actualItems === [['draft', 'DRAFT', null], ['applied', 'APPLIED', 1]], 'draft and approval rows');
        $relative = $restore->execute('SELECT storage_path FROM material_images')->fetchColumn(0);
        $file = "$root/media/$relative";
        $bytes = file_get_contents($file);
        file_put_contents($file, 'tampered');
        $deny(
            static fn() => GuestBackupRecord::media("$root/public", "$root/media", "$root/policies", $restore, true),
            'corrupt material image was accepted',
        );
        unlink($file);
        $deny(
            static fn() => GuestBackupRecord::media("$root/public", "$root/media", "$root/policies", $restore, true),
            'missing material image was accepted',
        );
        file_put_contents($file, $bytes);
        $orphan = dirname($file) . '/material-' . str_repeat('f', 64) . '.png';
        file_put_contents($orphan, $bytes);
        $deny(
            static fn() => GuestBackupRecord::media("$root/public", "$root/media", "$root/policies", $restore, true),
            'unclassified material image was accepted',
        );
        $require(is_file($orphan) && is_file($file), 'media inventory preserved both files');
        unlink($orphan);
        $deny(static fn() => GuestRestoreSql::import($restore, $dump, GuestDataInventory::LATEST_GENERATION), 'nonempty DB overwritten');
        mkdir("$work/guest-release");
        mkdir("$work/tmp");
        mkdir("$work/tmp/sessions");
        if (!is_dir("$work/media/imports")) {
            mkdir("$work/media/imports");
        }
        file_put_contents("$work/tmp/sessions/sess_fixture", 'obsolete');
        file_put_contents("$work/media/imports/fixture.upload", 'obsolete');
        file_put_contents("$work/environment.json", '{"LEARNING_SESSION_EPOCH":"old","OPERATION_CONTEXT_EPOCH":"old",'
            . '"SECURITY_SALT":"old","OPERATION_CONTEXT_KEYS":"old"}');
        $oldLearning = bin2hex(random_bytes(16));
        putenv("LEARNING_SESSION_EPOCH=$oldLearning");
        putenv('OPERATION_CONTEXT_EPOCH=' . bin2hex(random_bytes(16)));
        putenv('OPERATION_CONTEXT_ACTIVE_KEY=original');
        putenv('OPERATION_CONTEXT_KEYS=' . json_encode(['original' => bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR));
        $admin = new AdminAuth($source);
        $oldAdmin = $admin->login('fixture_owner', 'Local fixture password only!');
        $cookieBody = bin2hex(random_bytes(32)) . '.' . (time() + 600);
        $oldGuest = $cookieBody . '.' . hash_hmac(
            'sha256',
            "restored:$oldLearning:guest-practice:identity:$cookieBody",
            Security::getSalt(),
        );
        $actor = GuestStore::boundActor($oldGuest);
        $require($actor !== null, 'initial guest identity was invalid');
        $subject = ['guest', $actor, null];
        $scope = ['example', '2026', 'NORMAL', null, null, null];
        $oldOperation = (new OperationContext($source))->issue($subject, 'start', $scope);
        $csrf = new class extends CsrfProtectionMiddleware {
            public function accepts(string $token): bool
            {
                return $this->_verifyToken($token);
            }
        };
        $oldCsrf = $csrf->createToken();
        $require($csrf->accepts($oldCsrf), 'initial CSRF cookie was invalid');
        $auditCount = (int)$writer->execute('SELECT COUNT(*) FROM admin_audit_logs')->fetchColumn(0);
        GuestInvalidation::invalidate($source, $work, "$work/tmp", "$work/media", str_repeat('a', 64));
        [$settings] = WorkbooksPrivateJson::read("$work/environment.json");
        foreach (['LEARNING_SESSION_EPOCH', 'OPERATION_CONTEXT_EPOCH', 'SECURITY_SALT', 'OPERATION_CONTEXT_KEYS'] as $key) {
            $require($settings[$key] !== 'old', 'short-lived context remained valid');
        }
        $require(scandir("$work/tmp/sessions") === ['.', '..'] && !file_exists("$work/media/imports"), 'old files active');
        $require((int)$writer->execute('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(0) === 0, 'old admin session active');
        $require(
            (int)$writer->execute('SELECT COUNT(*) FROM admin_audit_logs')->fetchColumn(0) === $auditCount,
            'old audit removed',
        );
        foreach ($settings as $name => $value) {
            putenv("$name=$value");
        }
        Security::setSalt($settings['SECURITY_SALT']);
        $require(GuestStore::boundActor($oldGuest) === null, 'old guest cookie accepted');
        $require(!$csrf->accepts($oldCsrf) && $csrf->accepts($csrf->createToken()), 'old CSRF context accepted');
        try {
            (new OperationContext($source))->authorize(
                $oldOperation['operation_context'],
                $oldOperation['operation_id'],
                $subject,
                'start',
                $scope,
            );
            throw new RuntimeException('old signed context accepted');
        } catch (ForbiddenException) {
            // Expected after both epoch and key rotation.
        }
        $deny(static fn() => $admin->screen($oldAdmin), 'old admin cookie accepted');
        $newAdmin = $admin->login('fixture_owner', 'Local fixture password only!');
        $require($admin->screen($newAdmin)['role'] === 'OWNER', 'fresh admin session rejected');
        echo "MySQL $version. SQL restore, empty DB, member and cross-DB rejection, media and invalidation PASS.\n";
    }
} catch (Throwable $error) {
    // Use fixed assertion labels and synthetic metadata only.
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
