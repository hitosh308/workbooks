<?php
declare(strict_types=1);

namespace App\Test\Support\Dev008;

use App\Service\Account\MemberAuthException;
use App\Service\Admin\AdminAuth;
use App\Service\Admin\AdminDenied;
use App\Service\Admin\AdminPassword;
use App\Service\Admin\CatalogImport;
use App\Service\Admin\CatalogImportInput;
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
    private int $ownerId;
    private string $prefix;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new Connection(self::config());
        self::assertTrue(MemberAdmission::isolatedDatabase($this->db));
        self::assertEquals(1, $this->db->execute('SELECT @@skip_networking')->fetchColumn(0));
        $this->prefix = 'ci-' . bin2hex(random_bytes(5)) . '-';
        [$this->token, $this->ownerId] = $this->admin('OWNER');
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

    public function testReceiptApprovalIsAtomicAndBindsTheEntireSelectionToOneDecision(): void
    {
        $receipt = $this->save($this->example());
        $decisions = $this->decisions();
        $selection = [];
        foreach (array_slice($receipt['draft_ids'], 0, 2) as $id) {
            $review = $decisions->review($id);
            self::assertSame([], $review['plan']['holds']);
            $selection[$id] = [
                'revision' => (int)$review['item']['revision'], 'hash' => $review['plan']['planHash'],
                'republish' => false, 'videoConfirmed' => false,
            ];
        }
        $batch = $receipt['id'];
        $cert = $receipt['certification_id'];
        $uuid = Text::uuid();
        $approve = fn(array $entries) => (new AdminAuth($this->db))->approvePresentationReceipt(
            $this->token,
            self::PASSWORD,
            $decisions,
            $batch,
            $cert,
            $uuid,
            'correction',
            $entries,
        );
        $stale = $selection;
        $stale[array_key_last($stale)]['hash'] = str_repeat('0', 64);
        $this->denied(409, fn() => $approve($stale));
        self::assertEquals(0, $this->scalar(
            "SELECT COUNT(*) FROM catalog_import_items WHERE batch_id=? AND status='APPLIED'",
            [$batch],
        ));
        self::assertEquals(0, $this->scalar(
            'SELECT COUNT(*) FROM certification_profiles WHERE certification_id=?',
            [$cert],
        ));
        $first = $approve($selection);
        self::assertFalse($first['replayed']);
        self::assertSame(2, $first['count']);
        $this->denied(409, fn() => $approve(array_slice($selection, 1, 1, true)));
        self::assertTrue($approve(array_reverse($selection, true))['replayed']);
        self::assertEquals(2, $this->scalar(
            "SELECT COUNT(*) FROM admin_audit_logs a JOIN catalog_import_items i ON i.id=a.target_id
             WHERE i.batch_id=? AND a.action='catalog-draft-approve' AND a.result='OK'
                 AND JSON_UNQUOTE(JSON_EXTRACT(a.details,'$.bulk_decision_id'))=?",
            [$batch, $uuid],
        ));
    }

    public function testSourcePublicLinkUpdatesKeepReferencedMasterAndRequireLinkEvidence(): void
    {
        $document = $this->example();
        $code = $document['sources'][0]['code'];
        $internal = $document['sources'][0]['url'];
        $select = fn(): array => $this->db->execute('SELECT * FROM sources WHERE code=?', [$code])->fetch('assoc');
        $this->save($document);
        $before = $select();
        self::assertNull($before['public_url']);
        $links = fn(): array => $this->db->execute(
            'SELECT * FROM exam_version_sources WHERE source_id=? ORDER BY id',
            [$before['id']],
        )->fetchAll('assoc');
        $references = $links();
        self::assertNotEmpty($references);

        $settings = ['code' => $code, 'public_url' => $internal, 'link_conditions' => '詳細ページへのリンク可',
            'link_basis' => '公式掲載条件のリンク条項を確認'];
        $this->save($this->patch(['sources' => [$settings]]));
        self::assertSame($internal, $select()['public_url']);
        $other = 'https://example.invalid/public';
        $missingBasis = $this->patch(['sources' => [['code' => $code, 'public_url' => $other]]]);
        self::assertSame(422, $this->service->dryRun($this->token, $this->json($missingBasis))['status']);
        $this->save($this->patch(['sources' => [array_replace($settings, ['public_url' => $other])]]));
        $this->save($this->patch(['sources' => [['code' => $code]]]));
        self::assertSame($other, $select()['public_url']);

        $unsafe = $this->patch(['sources' => [array_replace($settings, ['public_url' => 'https://a@b.invalid'])]]);
        self::assertSame(422, $this->service->dryRun($this->token, $this->json($unsafe))['status']);
        $modifiedInternal = $this->patch(['sources' => [['code' => $code, 'url' => $other]]]);
        self::assertSame(422, $this->service->dryRun($this->token, $this->json($modifiedInternal))['status']);

        $this->save($this->patch(['sources' => [['code' => $code, 'public_url' => null]]]));
        $after = $select();
        self::assertNull($after['public_url']);
        self::assertSame($settings['link_basis'], $after['link_basis']);
        $identity = array_flip(['id', 'code', 'title', 'url']);
        self::assertSame(array_intersect_key($before, $identity), array_intersect_key($after, $identity));
        self::assertSame($references, $links());
    }

    public function testProductionCreatesMultipleEditionsAndOwnerApprovalRequiresReauthentication(): void
    {
        $document = $this->example(format: CatalogImportInput::AUT_FORMAT);
        $document['profile'] = $this->example()['profile'];
        [$admin] = $this->admin('ADMIN');
        $before = $this->snapshot();
        $preview = $this->service->dryRun($admin, $this->json($document));
        self::assertSame(200, $preview['status'], $this->json($preview));
        self::assertSame($before, $this->snapshot());
        $details = array_column($preview['details'], null, 'path');
        self::assertSame('AUT_APPROVED', $details['/aut_production/0']['destination']);
        self::assertSame('AUT_PENDING', $details['/aut_production/1']['destination']);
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
        self::assertSame(['APPROVED', 'PENDING'], array_column($receipt['aut_production'], 'approval_status'));
        self::assertSame([1, null], array_column($receipt['aut_production'], 'active_revision_no'));
        $rows = $this->db->execute(
            'SELECT p.enabled,p.active_revision_id,r.id,r.approved_by,r.approved_at,
                (s.enabled AND p.enabled AND p.active_revision_id=r.id AND r.approval_status=\'APPROVED\') AS reservable
             FROM aut_profiles p JOIN exam_versions e ON e.id=p.exam_version_id
             JOIN aut_profile_revisions r ON r.profile_id=p.id CROSS JOIN aut_system_settings s
             WHERE e.certification_id=? ORDER BY e.code',
            [$receipt['certification_id']],
        )->fetchAll('assoc');
        self::assertEquals($this->ownerId, $rows[0]['approved_by']);
        self::assertNotNull($rows[0]['approved_at']);
        self::assertSame($rows[0]['id'], $rows[0]['active_revision_id']);
        self::assertNull($rows[1]['approved_by']);
        self::assertNull($rows[1]['approved_at']);
        self::assertSame([0, 0], array_map('intval', array_column($rows, 'reservable')));
        $review = $this->decisions()->review($receipt['draft_ids'][0]);
        self::assertSame(CatalogImportInput::AUT_FORMAT, $review['item']['format']);
        $this->approve($receipt['draft_ids'][0]);
        $replay = $this->confirm($document, '');
        self::assertTrue($replay['replayed']);
        self::assertEquals($receipt['aut_production'], $replay['aut_production']);
    }

    public function testProductionUpdatesWholeRevisionAndPreservesActiveOnIncompleteInput(): void
    {
        $cert = $this->save($this->example())['certification_id'];
        $create = $this->example(format: CatalogImportInput::AUT_FORMAT);
        $first = ['format' => CatalogImportInput::AUT_FORMAT] + $this->patch([
            'aut_production' => [$create['aut_production'][0]],
        ]);
        $initial = $this->save($first)['aut_production'][0];
        self::assertSame(1, $initial['active_revision_no']);
        $patch = $this->example('patch', CatalogImportInput::AUT_FORMAT);
        self::assertSame(2, $this->save($patch)['aut_production'][0]['active_revision_no']);
        $patch['request_id'] = Text::uuid();
        $patch['aut_production'][0] = array_reverse($patch['aut_production'][0], true);
        $same = $this->save($patch)['aut_production'][0];
        self::assertSame(2, $same['revision_no']);
        self::assertFalse($same['changed']);

        $pending = $patch;
        $pending['request_id'] = Text::uuid();
        $pending['certification']['description'] = '資格情報は同時に反映される';
        $pending['aut_production'][0]['official_references'] = [['status' => 'UNAVAILABLE']];
        $preview = $this->service->dryRun($this->token, $this->json($pending));
        $warning = array_column($preview['details'], null, 'path')['/aut_production/0'];
        self::assertSame(200, $preview['status']);
        self::assertContains('有効な設定版を維持し、この候補は未承認として保存します。', $warning['warnings']);
        $receipt = $this->confirm($pending, $preview['confirmation']);
        self::assertSame(3, $receipt['aut_production'][0]['revision_no']);
        self::assertSame('PENDING', $receipt['aut_production'][0]['approval_status']);
        self::assertSame(2, $receipt['aut_production'][0]['active_revision_no']);
        self::assertTrue($receipt['aut_production'][0]['preserved_active']);
        self::assertSame('資格情報は同時に反映される', $this->scalar('SELECT description FROM certifications WHERE id=?', [$cert]));

        $before = $this->productionSnapshot($cert);
        $omitted = array_diff_key($patch, ['aut_production' => true, 'certification' => true]);
        $omitted['request_id'] = Text::uuid();
        self::assertSame([], $this->save($omitted)['aut_production']);
        $omitted['request_id'] = Text::uuid();
        self::assertSame([], $this->save($omitted + ['aut_production' => []])['aut_production']);
        self::assertSame($before, $this->productionSnapshot($cert));
        self::assertSame([1, 2, 3], array_map('intval', array_column($before, 'revision_no')));
        self::assertSame(['APPROVED', 'APPROVED', 'PENDING'], array_column($before, 'approval_status'));
        self::assertSame([1, 3, 3], array_map(
            static fn(array $row): int => json_decode($row['settings'], true, flags: JSON_THROW_ON_ERROR)['formats'][2]['weight'],
            $before,
        ));
        self::assertEquals($receipt['aut_production'], $this->confirm($pending, '')['aut_production']);
    }

    public function testProductionRejectsInvalidReferencesAndDetectsChangesToTheReviewedPlan(): void
    {
        $this->save($this->example());
        $foreign = $this->example(format: CatalogImportInput::AUT_FORMAT);
        $foreign = json_decode(
            str_replace($this->prefix, $this->prefix . 'other-', $this->json($foreign)),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $this->save($foreign);
        $patch = $this->example('patch', CatalogImportInput::AUT_FORMAT);
        $bad = $patch;
        $bad['aut_production'][0]['allocations'][0]['knowledge_code'] = $this->prefix . 'other-cloud-types';
        $bad['aut_production'][0]['allocations'][0]['evidence'][0]['reference_location'] = 'unregistered location';
        $bad['aut_production'][0]['allocations'][0]['format_codes'] = ['unknown-format'];
        $bad['aut_production'][0]['official_references'][0]['source_code'] = $this->prefix . 'other-sky-syllabus';
        $bad['aut_production'][] = ['exam_version_code' => $this->prefix . 'other-2026'];
        $preview = $this->service->dryRun($this->token, $this->json($bad));
        self::assertSame(422, $preview['status']);
        self::assertNull($preview['confirmation']);
        self::assertSame([
            '/aut_production/0/allocations/0/format_codes', '/aut_production/0/allocations/0/domain_codes/0',
            '/aut_production/0/allocations/0/evidence/0', '/aut_production/0/official_references/0/source_code',
            '/aut_production/1/exam_version_code',
        ], array_column(array_filter($preview['details'], static fn(array $r): bool => $r['operation'] === 'ERROR'), 'path'));
        $this->denied(409, fn() => $this->confirm($bad, 'not a proof'));

        $preview = $this->service->dryRun($this->token, $this->json($patch));
        self::assertSame(200, $preview['status']);
        $concurrent = $patch;
        unset($concurrent['certification']);
        $concurrent['request_id'] = Text::uuid();
        $concurrent['aut_production'][0]['formats'][2]['weight'] = 2;
        $this->save($concurrent);
        $before = $this->snapshot(false);
        $this->denied(409, fn() => $this->confirm($patch, $preview['confirmation']));
        self::assertSame($before, $this->snapshot(false));
    }

    public function testProductionCanApprovePublishedReferenceMetadataWithoutAnItemIndex(): void
    {
        $document = $this->example(format: CatalogImportInput::AUT_FORMAT);
        $official = $document['aut_production'][0]['official_references'][0];
        $official['status'] = 'PUBLISHED';
        $official['usage_terms'] = '公開元への参照による比較が可能。';
        $official['verification_mode'] = 'RELATED_CANDIDATES';
        $official['verification_evidence'] = '試験要項から試験版の公開案内と利用条件を確認。';
        $document['aut_production'][0]['official_references'] = [$official];
        $document['aut_production'][0]['allocations'][0]['format_codes'] =
            array_column($document['aut_production'][0]['formats'], 'code');
        $receipt = $this->save($document);
        self::assertSame('APPROVED', $receipt['aut_production'][0]['approval_status']);
        $stored = $this->scalar(
            "SELECT JSON_UNQUOTE(JSON_EXTRACT(r.settings,'$.official_references[0].verification_mode'))
             FROM aut_profile_revisions r JOIN aut_profiles p ON r.id=p.active_revision_id
             JOIN exam_versions e ON e.id=p.exam_version_id WHERE e.certification_id=?",
            [$receipt['certification_id']],
        );
        self::assertSame('RELATED_CANDIDATES', $stored);
    }

    public function testProductionFailureRollsBackMasterReceiptAndPreviouslySavedRevision(): void
    {
        $document = $this->example(format: CatalogImportInput::AUT_FORMAT);
        $preview = $this->service->dryRun($this->token, $this->json($document));
        self::assertSame(200, $preview['status'], $this->json($preview));
        $before = $this->snapshot(false);
        $this->db->execute("CREATE TRIGGER catalog_aut_fixture_failure BEFORE INSERT ON aut_profile_revisions FOR EACH ROW
            BEGIN IF NEW.approval_status='PENDING' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='aut fixture'; END IF; END");
        try {
            $this->confirm($document, $preview['confirmation']);
            self::fail('Expected the second revision write to fail.');
        } catch (PDOException $error) {
            self::assertStringContainsString('aut fixture', $error->getMessage());
        } finally {
            $this->db->execute('DROP TRIGGER catalog_aut_fixture_failure');
        }
        self::assertSame($before, $this->snapshot(false));
        self::assertCount(2, $this->confirm($document, $preview['confirmation'])['aut_production']);
    }

    private function productionSnapshot(int $cert): array
    {
        return $this->db->execute(
            'SELECT p.*,r.* FROM aut_profiles p JOIN exam_versions e ON e.id=p.exam_version_id
             JOIN aut_profile_revisions r ON r.profile_id=p.id WHERE e.certification_id=? ORDER BY r.revision_no',
            [$cert],
        )->fetchAll('assoc');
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

    private function example(string $kind = 'create', string $format = CatalogImportInput::FORMAT): array
    {
        $json = (string)file_get_contents(ROOT . "/resources/catalog/$format.$kind.example.json");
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
            'catalog_import_batches', 'catalog_import_items', 'aut_system_settings', 'aut_profiles',
            'aut_profile_revisions', 'aut_jobs', 'aut_job_attempts'];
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
