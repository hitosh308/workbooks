<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Admin\AdminDenied;
use App\Service\Admin\AutProduction;
use App\Service\Content\Aut017Skill;
use App\Service\Content\AutQualityRule;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Response;
use Cake\Utility\Security;
use Cake\Utility\Text;
use RuntimeException;

final class AdminAutProductionController extends AdminController
{
    public const PATH = '/admin/aut-production';
    private const CAPACITY_DAYS = 14;
    private const MUTATIONS = [
        'reserve' => ['aut_jobs', false, '作問を予約しました。'],
        'retry' => ['aut_jobs', false, '新しい作問予約を登録しました。'],
        'change' => ['aut_jobs', false, '作問予約を変更しました。'],
        'cancel' => ['aut_jobs', false, '作問予約を取り消しました。'],
        'stop' => ['aut_system_settings', false, 'システム全体の自動作問を停止しました。'],
        'resume' => ['aut_system_settings', true, 'システム全体の自動作問を再開しました。'],
        'disable' => ['aut_profiles', false, '試験版の自動作問を無効にしました。'],
        'enable' => ['aut_profiles', true, '試験版の自動作問を有効にしました。'],
        'limit' => ['aut_system_settings', true, '日次制作上限を変更しました。'],
        'skill' => ['aut_system_settings', true, '共通制作設定を更新しました。'],
        'hold' => ['aut_jobs', false, '依頼の未公開問題を公開保留にしました。'],
        'release' => ['aut_jobs', true, '依頼の公開保留を解除しました。'],
        'close' => ['aut_jobs', true, '依頼を終了しました。'],
    ];

    /** Display the booking, execution or settings tab after the shared administrator check. */
    public function index(): Response
    {
        try {
            $query = $this->request->getQueryParams();
            $data = $this->page($query);
            $inputError = $data['rangeError'] ?? (isset($query['count']) ? ($data['countError'] ?? null) : null);
            if ($inputError !== null) {
                $this->setResponse($this->response->withStatus($inputError->getCode()));
            }
            $saved = $query['saved'] ?? null;
            $proof = $query['proof'] ?? null;
            if (
                is_string($saved) && isset(self::MUTATIONS[$saved]) && is_string($proof)
                && hash_equals($this->noticeProof($saved), $proof)
            ) {
                $data['notice'] = self::MUTATIONS[$saved][2];
            }
            $this->set($data);

            return $this->render('index');
        } catch (AdminDenied $error) {
            return $this->rejected($error);
        }
    }

    /** Apply the route's action with the required OWNER authentication and audit. */
    public function change(string $operation): Response
    {
        [$target, $reauthenticate] = self::MUTATIONS[$operation];
        $input = $this->request->getData();
        $password = $input['current'] ?? '';
        $tab = match ($operation) {
            'hold', 'release', 'close' => 'history',
            default => $target === 'aut_jobs' ? 'reservations' : 'settings',
        };
        $location = ['tab' => $tab];
        if ($tab === 'history' && is_string($input['job'] ?? null)) {
            $location['job'] = $input['job'];
        }
        try {
            $this->auth->importOperation(
                $this->token,
                'aut-production-' . $operation,
                fn(int $actor) => $this->production()->apply($operation, $input, $actor),
                password: $reauthenticate ? (is_string($password) ? $password : '') : null,
                targetType: $target,
                ownerOnly: true,
                reauthenticateOwner: $reauthenticate,
            );
        } catch (AdminDenied $error) {
            if (in_array($error->getCode(), [401, 403, 404], true)) {
                return $this->rejected($error);
            }
            $query = $location;
            if (in_array($operation, ['reserve', 'retry'], true)) {
                $query += array_intersect_key($input, array_flip(['from', 'to', 'profile', 'count']));
                if ($operation === 'retry' && isset($input['job'])) {
                    $query['retry'] = $input['job'];
                }
            }
            try {
                $data = $this->page($query);
            } catch (AdminDenied $viewError) {
                return $this->rejected($viewError);
            }
            $this->set($data + ['message' => $error->getMessage()]);
            $this->setResponse($this->response->withStatus($error->getCode()));

            return $this->render('index');
        }

        $query = http_build_query($location + ['saved' => $operation, 'proof' => $this->noticeProof($operation)]);

        return $this->response->withStatus(303)->withLocation(self::PATH . '?' . $query);
    }

    /**
     * @param array<string,mixed> $query Submitted page filters.
     * @return array<string,mixed>
     */
    private function page(array $query): array
    {
        return $this->auth->contentScreen($this->token, function (string $role) use ($query): array {
            $aut = $this->production();
            $owner = $role === 'OWNER';
            $tab = $this->tab($query['tab'] ?? null);
            $page = AutProduction::positive($query['page'] ?? '1', intdiv(PHP_INT_MAX, AutProduction::PAGE_SIZE));
            $today = AutProduction::today();
            $tomorrow = $today->modify('+1 day');
            $blockedDate = $aut->priorIssuingDay($today->format('Y-m-d'));
            $path = self::PATH;
            $data = compact('owner', 'path', 'tab', 'page', 'tomorrow', 'blockedDate');
            if ($tab === 'history') {
                $jobs = $aut->history($page);
                $detail = isset($query['job']) ? $aut->historyDetail(AutProduction::positive($query['job'])) : null;

                return $data + compact('jobs', 'detail');
            }
            $cert = isset($query['cert']) ? AutProduction::positive($query['cert']) : null;
            $system = $aut->system();
            $editions = $aut->editions($cert);
            $data += compact('system', 'editions', 'cert');
            if ($tab === 'settings') {
                $profiles = array_values(array_map('intval', array_filter(array_column($editions, 'profile_id'))));
                $pending = [];
                foreach ($aut->pending($profiles) as $candidate) {
                    $pending[$candidate['profile_id']][] = $candidate;
                }

                return $data + compact('pending') + [
                    'deployedSkill' => Aut017Skill::deployed(), 'deployedRule' => AutQualityRule::BATCH,
                ];
            }

            return $data + $this->reservations($aut, $query, $owner, $page, (int)$system['daily_question_limit']);
        });
    }

    /**
     * @param array<string,mixed> $query Submitted scheduling filters.
     * @return array<string,mixed>
     */
    private function reservations(AutProduction $aut, array $query, bool $owner, int $page, int $limit): array
    {
        $retry = null;
        if ($owner && isset($query['retry'])) {
            $retry = $aut->historyDetail(AutProduction::positive($query['retry']));
            if (!AutProduction::retryable($retry['status'])) {
                throw new AdminDenied('失敗・一部完了した依頼のみ再予約できます。', 409);
            }
        }

        $tomorrow = AutProduction::today()->modify('+1 day');
        $from = $query['from'] ?? $tomorrow->format('Y-m-d');
        $to = $query['to'] ?? $from;
        $rangeError = null;
        try {
            [$start, $end] = AutProduction::range($from, $to);
        } catch (AdminDenied $error) {
            $rangeError = $error;
            $start = $end = $tomorrow;
        }
        $days = (int)$start->diff($end)->days + 1;
        $capacityPage = min(
            AutProduction::positive($query['capacity_page'] ?? '1'),
            (int)ceil($days / self::CAPACITY_DAYS),
        );
        $first = $start->modify('+' . (($capacityPage - 1) * self::CAPACITY_DAYS) . ' days');
        $last = min($end, $first->modify('+' . (self::CAPACITY_DAYS - 1) . ' days'));
        $dates = iterator_to_array(AutProduction::dates($first, $last));
        $usage = $rangeError === null
            ? array_column($aut->capacity($dates[0], $last->format('Y-m-d')), 'occupied', 'scheduled_on') : [];
        $moreDays = $last < $end;
        $selected = $retry['profile_id'] ?? ($query['profile'] ?? null);
        $count = $query['count'] ?? $retry['question_count'] ?? min(AutProduction::DEFAULT_QUESTION_COUNT, $limit);
        $countError = null;
        try {
            AutProduction::positive($count, $limit, "1日当たりの問題数は1〜{$limit}問の整数を指定してください。");
        } catch (AdminDenied $error) {
            $countError = $error;
        }
        $groups = $aut->reservations($page);
        $uuid = Text::uuid();

        return compact(
            'retry',
            'from',
            'to',
            'dates',
            'usage',
            'capacityPage',
            'moreDays',
            'selected',
            'count',
            'rangeError',
            'countError',
            'groups',
            'uuid',
        );
    }

    /** Confirm the redirect originated in this administrator session without opening a PHP session. */
    private function noticeProof(string $operation): string
    {
        return hash_hmac('sha256', 'aut-production:' . $operation . ':' . $this->token, Security::getSalt());
    }

    /** Resolve a permitted tab after authenticating the request. */
    private function tab(mixed $tab): string
    {
        return in_array($tab, ['history', 'settings'], true) ? $tab : 'reservations';
    }

    /** Use the writer shared by the existing authorization transaction. */
    private function production(): AutProduction
    {
        $db = ConnectionManager::get('default');
        if (!$db instanceof Connection) {
            throw new RuntimeException('AUT production database unavailable.');
        }

        return new AutProduction($db);
    }
}
