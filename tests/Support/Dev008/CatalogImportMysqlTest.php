<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Account\MemberAuthException;
use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Admin\AdminPassword;
use App\Service\Admin\CatalogImport;
use App\Service\Admin\PresentationCatalog;
use App\Service\Admin\PresentationDecisions;
use App\Service\Deletion\MemberAdmission;
use Cake\Database\Connection;
use Cake\Database\Driver\Mysql;
use Cake\Utility\Text;
use Closure;
use PDOException;
use PHPUnit\Framework\TestCase;

final class CatalogImportMysqlTest extends TestCase
{
    private const PASSWORD = 'Catalog isolated test password 27!';
    private Connection $db;
    private CatalogImport $service;
    private string $token;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new Connection(self::config());
        self::assertTrue(MemberAdmission::isolatedDatabase($this->db));
        self::assertEquals(1, $this->db->execute('SELECT @@skip_networking')->fetchColumn(0));
        $this->prefix = 'ci-' . bin2hex(random_bytes(5)) . '-';
        [$this->token] = $this->admin('OWNER');
        $this->service = new CatalogImport($this->db);
        $root = $this->prefix . 'natural-sciences';
        $this->db->execute("INSERT INTO categories (code,name,status,created,modified)
             VALUES (?,'自然観測','DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))", [$root]);
        $this->db->execute(
            "INSERT INTO categories (code,name,sort_order,parent_id,status,created,modified)
             SELECT ?,'気象観測',10,id,'DRAFT',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM categories WHERE code=?",
            [$this->prefix . 'weather', $root],
        );
    }

    public function testCreationAndRelatedDraftsUseTheSameBatch(): void
    {
        $document = $this->example();
        $document['categories'] = array_reverse($document['categories']);
        $document['exam_domains'][] = [
            'exam_version_code' => $this->prefix . '2026', 'code' => 'dependent', 'parent' => 'clouds', 'name' => 'Child',
        ];
        unset($document['exam_versions'][1]['default_test_count'], $document['materials'][0]['checked_on']);
        [$admin] = $this->admin('ADMIN');
        $before = $this->snapshot();
        $preview = $this->service->dryRun($admin, $this->json($document));
        self::assertSame($before, $this->snapshot());
        self::assertSame(200, $preview['status'], json_encode($preview, JSON_UNESCAPED_UNICODE));
        self::assertSame(['new' => 25, 'update' => 0, 'unchanged' => 2, 'errors' => 0, 'warnings' => 0], $preview['counts']);
        $rows = array_column($preview['details'], null, 'path');
        self::assertSame(['before' => null, 'after' => 20], $rows['/exam_versions/1']['changes']['default_test_count']);
        self::assertSame(false, $rows['/exam_versions/0']['changes']['test_enabled']['after']);
        self::assertSame('67.25', $rows['/exam_profiles/0']['changes']['pass_rate_pct']['after']);
        self::assertSame(0, $rows['/exam_profiles/0']['changes']['fee_jpy']['after']);
        self::assertSame('MASTER', $rows['/exam_domains/0/knowledge/0']['destination']);
        $owner = $rows['/exam_domains/0/knowledge/0']['relation_owner'];
        self::assertSame('DRAFT', $owner['certification_status']);
        self::assertSame('DRAFT', $owner['exam_version_status']);
        self::assertSame('DRAFT', $owner['exam_domain_status']);
        self::assertSame($this->prefix . '2026', $owner['exam_version_code']);
        self::assertSame([], $rows['/exam_domains/0/knowledge/0']['impact']);
        self::assertSame('DRAFT', $rows['/materials/0/editions/1']['destination']);
        self::assertContains('公開には正規URL・情報出典・確認日が必要です。', $rows['/materials/0']['holds']);

        $this->denied(403, fn() => $this->service->confirm(
            $admin,
            $this->json($document),
            $preview['confirmation'],
            self::PASSWORD,
            'correction',
        ));
        $this->denied(401, fn() => $this->service->confirm(
            $this->token,
            $this->json($document),
            $preview['confirmation'],
            'Incorrect fixture password',
            'correction',
        ));
        $receipt = $this->confirm($document, $preview['confirmation']);
        self::assertCount(6, $receipt['draft_ids']);
        $cert = $receipt['certification_id'];
        self::assertSame('DRAFT', $this->scalar('SELECT status FROM certifications WHERE id=?', [$cert]));
        self::assertEquals(2, $this->scalar('SELECT COUNT(*) FROM exam_versions WHERE certification_id=?', [$cert]));
        self::assertSame($this->prefix . 'natural-sciences', $this->scalar(
            'SELECT p.code FROM categories c JOIN categories p ON p.id=c.parent_id WHERE c.code=?',
            [$this->prefix . 'weather'],
        ));
        self::assertSame('clouds', $this->scalar(
            "SELECT p.code FROM exam_domains d JOIN exam_domains p ON p.id=d.parent_id
             JOIN exam_versions e ON e.id=d.exam_version_id WHERE d.code='dependent' AND e.certification_id=?",
            [$cert],
        ));
        self::assertEquals(3, $this->scalar(
            'SELECT COUNT(*) FROM exam_version_sources s JOIN exam_versions e ON e.id=s.exam_version_id
             WHERE e.certification_id=?',
            [$cert],
        ));
        $review = $this->decisions()->review($receipt['draft_ids'][5]);
        self::assertNull($review['conflict']);
        self::assertCount(2, $review['plan']['editions']);
        self::assertSame('certification-catalog-1', $review['item']['format']);
        self::assertEquals(0, $this->scalar('SELECT COUNT(*) FROM materials WHERE code=?', [$this->prefix . 'sky-book']));
        $this->approve($receipt['draft_ids'][1]);
        self::assertSame('67.25', $this->scalar(
            'SELECT p.pass_rate_pct FROM exam_version_profiles p JOIN exam_versions e ON e.id=p.exam_version_id
             WHERE e.certification_id=?',
            [$cert],
        ));
        $document['request_id'] = strtoupper($document['request_id']);
        $replay = $this->confirm(array_reverse($document, true), '');
        self::assertTrue($replay['replayed']);
        self::assertSame($receipt['draft_ids'], $replay['draft_ids']);
        self::assertSame($receipt['id'], $replay['id']);
        self::assertEquals(1, $this->scalar(
            "SELECT COUNT(*) FROM admin_audit_logs WHERE action='catalog-batch-save' AND result='OK' AND target_id=?",
            [$receipt['id']],
        ));
        $this->denied(409, fn() => $this->confirm(array_replace($document, ['certification' => ['name' => 'Other']]), ''));
        [$other] = $this->admin('OWNER');
        $this->denied(409, fn() => $this->service->confirm(
            $other,
            $this->json($document),
            '',
            self::PASSWORD,
            'correction',
        ));
    }

    public function testRelationPreviewReportsOwningMastersAndTheirActualUse(): void
    {
        $document = $this->example();
        $patch = $this->patch([
            'certification' => [
                'categories' => $document['certification']['categories'],
                'aliases' => ['Fixture Alias', 'Additional Alias'],
            ],
            'exam_versions' => array_map(
                static fn(array $row): array => array_intersect_key($row, ['exam_version_code' => true, 'sources' => true]),
                $document['exam_versions'],
            ),
            'exam_domains' => array_map(
                static fn(array $row): array => array_intersect_key($row, [
                    'exam_version_code' => true, 'code' => true, 'knowledge' => true, 'sources' => true,
                ]),
                $document['exam_domains'],
            ),
        ]);
        $document['certification']['aliases'] = ['fixture alias'];
        unset($document['certification']['categories'], $document['exam_versions'][0]['sources']);
        unset($document['exam_versions'][1]['sources'], $document['exam_domains'][0]['sources']);
        unset($document['exam_domains'][0]['knowledge'], $document['exam_domains'][1]['knowledge']);
        $cert = $this->save($document)['certification_id'];
        $examCode = $this->prefix . '2026';
        $category = $this->prefix . 'natural-sciences';
        $this->db->execute("UPDATE certifications SET status='PUBLISHED' WHERE id=?", [$cert]);
        $this->db->execute("UPDATE exam_versions SET status='PUBLISHED' WHERE certification_id=? AND code=?", [
            $cert,
            $examCode,
        ]);
        $this->db->execute("UPDATE exam_domains d JOIN exam_versions e ON e.id=d.exam_version_id
            SET d.status='PUBLISHED' WHERE e.certification_id=? AND e.code=? AND d.code='clouds'", [$cert, $examCode]);
        $this->db->execute("UPDATE categories SET status='PUBLISHED' WHERE code=?", [$category]);

        $before = $this->snapshot();
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(200, $preview['status'], json_encode($preview, JSON_UNESCAPED_UNICODE));
        self::assertSame($before, $this->snapshot());
        $rows = array_column($preview['details'], null, 'path');
        $certOwner = [
            'certification_code' => $document['certification_code'],
            'certification_name' => $document['certification']['name'],
            'certification_status' => 'PUBLISHED',
        ];
        $examOwner = $certOwner + [
            'exam_version_code' => $examCode,
            'exam_version_name' => $document['exam_versions'][0]['name'],
            'exam_version_status' => 'PUBLISHED',
        ];
        $domainOwner = $examOwner + [
            'exam_domain_code' => 'clouds',
            'exam_domain_name' => $document['exam_domains'][0]['name'],
            'exam_domain_status' => 'PUBLISHED',
        ];
        $expected = [
            '/certification/categories/0' => [$certOwner, 'NEW', [
                'CERTIFICATION_DETAIL', 'CERTIFICATION_LISTING', 'CATEGORY_FILTER', 'RELATED_CERTIFICATIONS',
            ]],
            '/certification/categories/1' => [$certOwner, 'NEW', []],
            '/certification/aliases/0' => [$certOwner, 'UPDATE', ['CERTIFICATION_DETAIL', 'CERTIFICATION_LISTING']],
            '/certification/aliases/1' => [$certOwner, 'NEW', [
                'CERTIFICATION_DETAIL', 'CERTIFICATION_LISTING', 'CERTIFICATION_SEARCH',
            ]],
            '/exam_versions/0/sources/0' => [$examOwner, 'NEW', ['EXAM_REVIEW_EVIDENCE']],
            '/exam_domains/0/knowledge/0' => [$domainOwner, 'NEW', ['DOMAIN_REVIEW_EVIDENCE']],
            '/exam_domains/0/sources/0' => [$domainOwner, 'NEW', ['DOMAIN_REVIEW_EVIDENCE']],
        ];
        foreach ($expected as $path => [$owner, $operation, $uses]) {
            self::assertSame($owner, $rows[$path]['relation_owner'], $path);
            self::assertSame($operation, $rows[$path]['operation'], $path);
            self::assertSame('MASTER', $rows[$path]['destination'], $path);
            self::assertSame($uses ? [$owner + ['uses' => $uses]] : [], $rows[$path]['impact'], $path);
            self::assertSame(['関連情報は確定時にマスターへ直接反映されます。'], $rows[$path]['warnings'], $path);
        }
        self::assertSame(
            ['before' => 'fixture alias', 'after' => 'Fixture Alias'],
            $rows['/certification/aliases/0']['changes']['alias'],
        );
        foreach (['/exam_versions/1/sources/0', '/exam_domains/1/knowledge/0'] as $path) {
            self::assertSame('DRAFT', $rows[$path]['relation_owner']['exam_version_status']);
            self::assertSame([], $rows[$path]['impact']);
            self::assertSame([], $rows[$path]['warnings']);
        }

        $this->db->execute("UPDATE categories SET status='DRAFT' WHERE code=?", [$category]);
        $this->denied(409, fn() => $this->confirm($patch, $preview['confirmation']));
        $countCategories = 'SELECT COUNT(*) FROM certification_categories WHERE certification_id=?';
        self::assertEquals(0, $this->scalar($countCategories, [$cert]));
        $this->db->execute("UPDATE categories SET status='PUBLISHED' WHERE code=?", [$category]);

        $this->db->execute("UPDATE certifications SET status='SUSPENDED' WHERE id=?", [$cert]);
        $suspended = $this->service->dryRun($this->token, $this->json($patch));
        $rows = array_column($suspended['details'], null, 'path');
        foreach (['/certification/categories/0', '/certification/aliases/1'] as $path) {
            self::assertSame('SUSPENDED', $rows[$path]['relation_owner']['certification_status']);
            self::assertSame(['CERTIFICATION_DETAIL'], $rows[$path]['impact'][0]['uses']);
        }
        self::assertSame([], $rows['/exam_versions/0/sources/0']['impact']);
        self::assertSame([], $rows['/exam_domains/0/knowledge/0']['impact']);
        $this->db->execute("UPDATE certifications SET status='PUBLISHED' WHERE id=?", [$cert]);

        $receipt = $this->save($patch);
        self::assertSame([], $receipt['draft_ids']);
        self::assertEquals(2, $this->scalar($countCategories, [$cert]));
        self::assertSame('Fixture Alias', $this->scalar(
            "SELECT alias FROM certification_aliases WHERE certification_id=? AND normalized_alias='fixture alias'",
            [$cert],
        ));

        $patch['request_id'] = Text::uuid();
        $before = $this->snapshot();
        $unchanged = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame($before, $this->snapshot());
        self::assertSame(0, $unchanged['counts']['warnings']);
        $rows = array_column($unchanged['details'], null, 'path');
        foreach (['/certification/categories/0', '/certification/aliases/0', '/exam_domains/0/sources/0'] as $path) {
            self::assertSame('UNCHANGED', $rows[$path]['operation']);
            self::assertSame([], $rows[$path]['impact']);
            self::assertSame([], $rows[$path]['warnings']);
        }
    }

    public function testPatchPreservesOmissionsPublicationAndNumericValues(): void
    {
        $document = $this->example();
        unset($document['materials'][0]['offers']);
        $receipt = $this->save($document);
        $cert = $receipt['certification_id'];
        $this->approve($receipt['draft_ids'][2]);
        $this->approve($receipt['draft_ids'][5]);
        $this->db->execute("UPDATE certifications SET status='PUBLISHED' WHERE id=?", [$cert]);
        $this->db->execute("UPDATE exam_versions SET status='PUBLISHED' WHERE certification_id=?", [$cert]);
        $this->db->execute("INSERT INTO material_links
            (material_id,provider,affiliate_url,sort_order,status,created,modified)
            SELECT id,'example-asp','https://shop.example.invalid/original',9,'PUBLISHED',UTC_TIMESTAMP(),UTC_TIMESTAMP()
            FROM materials WHERE code=?", [$this->prefix . 'sky-book']);

        $patch = $this->example('patch');
        $patch['certification'] += ['categories' => [], 'aliases' => []];
        $patch['exam_versions'][0]['valid_from'] = null;
        $patch['materials'][0]['offers'] = [[
            'provider' => 'example-asp', 'previous_url' => 'https://shop.example.invalid/original', 'sort_order' => 0,
        ]];
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(200, $preview['status'], json_encode($preview, JSON_UNESCAPED_UNICODE));
        $rows = array_column($preview['details'], null, 'path');
        self::assertSame(['before' => '2027-01-01', 'after' => null], $rows['/exam_versions/0']['changes']['valid_from']);
        self::assertSame(['before' => true, 'after' => false], $rows['/exam_versions/0']['changes']['test_enabled']);
        self::assertSame(['before' => 3500, 'after' => 0], $rows['/exam_profiles/0']['changes']['fee_jpy']);
        self::assertSame(['before' => 9, 'after' => 0], $rows['/materials/0/offers/0']['changes']['sort_order']);
        self::assertCount(2, $rows['/materials/0']['impact']);
        $result = $this->confirm($patch, $preview['confirmation']);
        self::assertCount(2, $result['draft_ids']);
        $row = $this->db->execute('SELECT c.organization,c.description,c.status,c.default_exam_version_id,e.test_enabled,
            e.valid_from,e.default_test_count FROM certifications c JOIN exam_versions e ON e.id=c.default_exam_version_id
            WHERE c.id=?', [$cert])->fetch('assoc');
        self::assertNull($row['organization']);
        self::assertNotEmpty($row['description']);
        self::assertSame('PUBLISHED', $row['status']);
        self::assertEquals(0, $row['test_enabled']);
        self::assertNull($row['valid_from']);
        self::assertEquals(10, $row['default_test_count']);
        self::assertEquals(2, $this->scalar('SELECT COUNT(*) FROM certification_categories WHERE certification_id=?', [$cert]));
        self::assertEquals(1, $this->scalar('SELECT COUNT(*) FROM certification_aliases WHERE certification_id=?', [$cert]));
        self::assertEquals(3500, $this->scalar('SELECT fee_jpy FROM exam_version_profiles WHERE exam_version_id=?', [
            $row['default_exam_version_id'],
        ]));
        self::assertEquals(2, $this->scalar(
            'SELECT COUNT(*) FROM material_exam_versions l JOIN materials m ON m.id=l.material_id WHERE m.code=?',
            [$this->prefix . 'sky-book'],
        ));
        self::assertEquals(9, $this->scalar(
            'SELECT sort_order FROM material_links WHERE affiliate_url=?',
            ['https://shop.example.invalid/original'],
        ));

        $this->approve($result['draft_ids'][0]);
        $patch['request_id'] = Text::uuid();
        $patch['materials'][0] = ['code' => $this->prefix . 'sky-book', 'editions' => [], 'offers' => []];
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(200, $preview['status'], json_encode($preview, JSON_UNESCAPED_UNICODE));
        self::assertSame(0, $preview['counts']['update']);
        self::assertSame([], $this->confirm($patch, $preview['confirmation'])['draft_ids']);
    }

    public function testValidationAndConcurrentChangesPreventAnyApply(): void
    {
        $document = $this->example();
        $document['categories'][0]['parent'] = $this->prefix . 'weather';
        $document['categories'][1]['sort_order'] = 20;
        $document['categories'][] = ['code' => 'missing-category', 'name' => '未登録'];
        $document['certification']['categories'][] = 'missing-category';
        $document['exam_domains'][0]['parent'] = 'missing';
        $document['exam_profiles'][0]['exam_version_code'] = 'other-exam';
        $document['default_exam_version_code'] = $this->prefix . '2026';
        $before = $this->snapshot();
        $preview = $this->service->dryRun($this->token, $this->json($document));
        self::assertSame(422, $preview['status']);
        self::assertSame($before, $this->snapshot());
        $errors = array_filter($preview['details'], static fn(array $row): bool => $row['operation'] === 'ERROR');
        self::assertSame([
            '/categories/0', '/categories/1', '/categories/2', '/exam_domains/0', '/certification/categories/2',
            '/default_exam_version_code', '/exam_profiles/0',
        ], array_column($errors, 'path'));
        self::assertNull($preview['confirmation']);
        $this->denied(409, fn() => $this->confirm($document, 'untrusted'));

        $document = $this->example();
        $receipt = $this->save($document);
        $this->approve($receipt['draft_ids'][1]);
        $this->approve($receipt['draft_ids'][3]);
        $patch = $this->patch([
            'sources' => [['code' => $this->prefix . 'sky-syllabus', 'edition' => null]],
            'exam_versions' => [['exam_version_code' => $this->prefix . '2026', 'valid_to' => '2026-12-19']],
            'exam_profiles' => [['exam_version_code' => $this->prefix . '2026', 'pass_rate_pct' => null]],
        ]);
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(3, $preview['counts']['errors'], json_encode($preview, JSON_UNESCAPED_UNICODE));
        $patch = $this->patch(['certification' => ['name' => 'Patched'], 'categories' => [
            ['code' => $this->prefix . 'weather', 'parent' => $this->prefix . 'natural-sciences'],
        ]]);
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(200, $preview['status']);
        $this->db->execute('UPDATE categories SET parent_id=NULL WHERE code=?', [$this->prefix . 'weather']);
        $this->denied(409, fn() => $this->confirm($patch, $preview['confirmation']));
        self::assertNotSame('Patched', $this->scalar('SELECT name FROM certifications WHERE id=?', [
            $receipt['certification_id'],
        ]));
        self::assertFalse($this->scalar('SELECT id FROM catalog_import_batches WHERE request_uuid=?', [$patch['request_id']]));
    }

    public function testDraftWriteFailureRollsBackMasterUpdatesAndReceipt(): void
    {
        $document = $this->example();
        $preview = $this->service->dryRun($this->token, $this->json($document));
        self::assertSame(200, $preview['status']);
        $before = $this->snapshot(false);
        $this->db->execute("CREATE TRIGGER catalog_fixture_failure BEFORE INSERT ON catalog_import_items FOR EACH ROW
            BEGIN IF NEW.kind='EXAM_PROFILE' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='catalog fixture'; END IF; END");
        try {
            $this->confirm($document, $preview['confirmation']);
            self::fail('Expected fixture write failure.');
        } catch (PDOException $error) {
            self::assertStringContainsString('catalog fixture', $error->getMessage());
        } finally {
            $this->db->execute('DROP TRIGGER catalog_fixture_failure');
        }
        self::assertSame($before, $this->snapshot(false));
        self::assertCount(6, $this->confirm($document, $preview['confirmation'])['draft_ids']);
    }

    public function testSharedMaterialScopeAndForeignEditionAreChecked(): void
    {
        $document = $this->example();
        unset($document['materials'][0]['offers']);
        $receipt = $this->save($document);
        $this->approve($receipt['draft_ids'][5]);
        $code = $this->prefix . 'sky-book';
        $patch = $this->patch(['materials' => [['code' => $code, 'title' => 'Shared fixture updated']]]);
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(200, $preview['status']);
        self::assertCount(2, $preview['details'][0]['impact']);

        $other = $this->patch([
            'certification' => ['name' => 'Another qualification'],
            'exam_versions' => [['exam_version_code' => $this->prefix . 'foreign', 'name' => 'Another edition']],
            'materials' => [['code' => $code, 'editions' => [[
                'exam_version_code' => $this->prefix . 'foreign', 'sort_order' => 0,
            ]]]],
        ]);
        $other['certification_code'] = $this->prefix . 'foreign-cert';
        $shared = $this->save($other);
        $this->approve($shared['draft_ids'][0]);
        $this->denied(409, fn() => $this->confirm($patch, $preview['confirmation']));
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertCount(3, $preview['details'][0]['impact']);
        self::assertSame(1, $preview['counts']['warnings']);
        $patch['materials'][0]['editions'] = [['exam_version_code' => $this->prefix . 'foreign', 'sort_order' => 0]];
        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(422, $preview['status']);
        self::assertSame('/materials/0/editions/0', $preview['details'][0]['path']);
    }

    public function testWriteAdmissionDenialLeavesTheDatabaseUnchanged(): void
    {
        $document = $this->patch(['certification' => ['name' => 'Fixture']]);
        $preview = $this->service->dryRun($this->token, $this->json($document));
        self::assertSame(200, $preview['status']);
        $before = $this->snapshot();
        $previous = getenv('WITHDRAWAL_ADMISSION');
        putenv('WITHDRAWAL_ADMISSION=closed');
        try {
            $this->confirm($document, $preview['confirmation']);
            self::fail('Expected write admission to deny the operation.');
        } catch (MemberAuthException $error) {
            self::assertSame(503, $error->getCode());
        } finally {
            putenv($previous === false ? 'WITHDRAWAL_ADMISSION' : 'WITHDRAWAL_ADMISSION=' . $previous);
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testConcurrentConfirmationsReturnOneReceiptAndOneAuditedWrite(): void
    {
        $document = $this->example();
        $preview = $this->service->dryRun($this->token, $this->json($document));
        self::assertSame(200, $preview['status']);
        $worker = <<<'WORKER'
            require 'tests/bootstrap.php';
            $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            [$config, $token, $json, $confirmation, $password] = $input;
            $catalog = new App\Service\Admin\CatalogImport(new Cake\Database\Connection($config));
            echo json_encode($catalog->confirm($token, $json, $confirmation, $password, 'correction'), JSON_THROW_ON_ERROR);
            WORKER;
        $children = [];
        foreach ([$document['request_id'], strtoupper($document['request_id'])] as $uuid) {
            $document['request_id'] = $uuid;
            $process = proc_open([PHP_BINARY, '-r', $worker], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, ROOT);
            self::assertIsResource($process);
            $data = $this->json([self::config(), $this->token, $this->json($document), $preview['confirmation'], self::PASSWORD]);
            $children[] = [$process, $pipes, $data];
        }
        foreach ($children as [, [$stdin], $data]) {
            fwrite($stdin, $data);
            fclose($stdin);
        }
        $results = [];
        foreach ($children as [$process, [, $out, $err]]) {
            $stdout = stream_get_contents($out);
            $stderr = stream_get_contents($err);
            fclose($out);
            fclose($err);
            self::assertSame(0, proc_close($process), $stderr);
            $results[] = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        }
        self::assertSame($results[0]['id'], $results[1]['id']);
        self::assertNotSame($results[0]['replayed'], $results[1]['replayed']);
        self::assertSame($results[0]['draft_ids'], $results[1]['draft_ids']);
        self::assertEquals(1, $this->scalar('SELECT COUNT(*) FROM catalog_import_batches WHERE request_uuid=?', [
            $document['request_id'],
        ]));
    }

    private function decisions(): PresentationDecisions
    {
        return new PresentationDecisions($this->db, new PresentationCatalog($this->db));
    }

    private function approve(int $id): void
    {
        $decisions = $this->decisions();
        $review = $decisions->review($id);
        self::assertNull($review['conflict']);
        (new AdminAuth($this->db))->importOperation(
            $this->token,
            'catalog-draft-approve',
            fn(int $actor) => $decisions->decide(
                $id,
                $actor,
                'approve',
                Text::uuid(),
                1,
                $review['plan']['planHash'],
                'correction',
                false,
                false,
            ),
            password: self::PASSWORD,
            targetType: 'catalog_import_items',
            ownerOnly: true,
        );
    }

    private function admin(string $role): array
    {
        $login = $this->prefix . strtolower($role) . bin2hex(random_bytes(4));
        $id = (int)$this->db->execute("INSERT INTO admins(login_id,password_hash,role,status,password_changed_at,created,modified)
            VALUES (?,?,?,'ACTIVE',UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())", [
            $login, AdminPassword::hash(self::PASSWORD), $role,
        ])->lastInsertId();

        return [(new AdminAuth($this->db))->login($login, self::PASSWORD), $id];
    }

    private function denied(int $code, Closure $call): void
    {
        try {
            $call();
            self::fail("Expected denial $code.");
        } catch (AdminDenied $error) {
            self::assertSame($code, $error->getCode(), $error->getMessage());
        }
    }

    private function example(string $kind = 'create'): array
    {
        $json = (string)file_get_contents(ROOT . "/resources/catalog/certification-catalog-1.$kind.example.json");
        $input = json_decode(str_replace('example-', $this->prefix, $json), true, flags: JSON_THROW_ON_ERROR);
        $input['request_id'] = Text::uuid();

        return $input;
    }

    private function patch(array $fields): array
    {
        return ['format' => 'certification-catalog-1', 'request_id' => Text::uuid(),
            'certification_code' => $this->prefix . 'sky-observation'] + $fields;
    }

    private function save(array $document): array
    {
        $preview = $this->service->dryRun($this->token, $this->json($document));
        self::assertSame(200, $preview['status'], json_encode($preview, JSON_UNESCAPED_UNICODE));

        return $this->confirm($document, $preview['confirmation']);
    }

    private function confirm(array $document, string $confirmation): array
    {
        return $this->service->confirm($this->token, $this->json($document), $confirmation, self::PASSWORD, 'correction');
    }

    private function snapshot(bool $includeAuth = true): array
    {
        $tables = ['certifications', 'categories', 'certification_categories', 'certification_aliases', 'exam_versions',
            'exam_domains', 'knowledge_items', 'sources', 'exam_version_sources', 'exam_domain_knowledge_items', 'materials',
            'material_exam_versions', 'material_links', 'certification_profiles', 'exam_version_profiles', 'exam_occurrences',
            'catalog_import_batches', 'catalog_import_items'];
        if ($includeAuth) {
            array_push($tables, 'admins', 'admin_sessions', 'admin_audit_logs');
        }

        return array_map(fn(string $table): array => $this->db->execute("SELECT * FROM $table")->fetchAll('assoc'), $tables);
    }

    private function scalar(string $sql, array $params = []): mixed
    {
        return $this->db->execute($sql, $params)->fetchColumn(0);
    }

    private function json(array $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function config(): array
    {
        $socket = getenv('DEV004_MYSQL_SOCKET');
        self::assertMatchesRegularExpression('~\A/tmp/dev008-ci\.[A-Za-z0-9]+/socket/mysql\.sock\z~', $socket ?: '');

        return ['driver' => Mysql::class, 'database' => 'dev004_sandbox', 'username' => 'dev004_sandbox',
            'password' => getenv('DEV004_MYSQL_PASSWORD'), 'unix_socket' => $socket, 'timezone' => 'UTC'];
    }
}
