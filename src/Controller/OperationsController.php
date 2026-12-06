<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Account\MemberSessions;
use App\Service\Operations\MemberSubmissions;
use App\Service\Practice\OperationContext;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Response;
use RuntimeException;

final class OperationsController extends AppController
{
    /** S007/S018 and their member-only submission endpoints. */
    public function submission(string $kind): Response
    {
        $db = ConnectionManager::get('default');
        if (!$db instanceof Connection) {
            throw new RuntimeException('Operations database unavailable');
        }
        $token = $this->request->getCookie(MemberSessions::COOKIE);
        $auth = (new MemberSessions($db))->authenticate($token);
        $member = $auth->requireMember();
        $actor = MemberSessions::actorContext($token);
        $service = new MemberSubmissions($db);
        $report = $kind === 'question-reports';
        $target = $report ? ['certification_code', 'exam_version_code', 'question_code', 'question_version'] : [];
        $returnTo = $this->request->getQuery('return_to') ?? $this->request->getData('return_to');
        $returnTo = $report && is_string($returnTo) && preg_match(
            '~^/(?:practice|mock-test)/[a-f0-9-]{36}/explanation/[1-9][0-9]*$~D',
            $returnTo,
        ) ? $returnTo : null;
        $this->set(compact('returnTo'));
        if ($this->request->is(['get', 'head'])) {
            $fields = array_intersect_key($this->request->getQueryParams(), array_flip($target));
            if ($report) {
                $service->question($fields);
            }
            $fields += (new OperationContext($db))->issue(
                ['member', (string)$member, $auth->incarnationUuid],
                $kind,
                OperationContext::target($kind, $fields),
            );
            unset($fields['expires_at']);
            $fields['actor'] = $actor;
            $fields['return_to'] = $returnTo;
            $this->set(compact('fields', 'report', 'kind'));

            return $this->render('submission');
        }
        $api = str_starts_with($this->request->getPath(), '/api/');
        $input = $this->request->getData();
        $submittedActor = $api ? $this->request->getHeaderLine('X-Actor-Context') : ($input['actor'] ?? '');
        if (!is_string($submittedActor) || !hash_equals($actor, $submittedActor)) {
            throw new ForbiddenException('画面を開き直してください。');
        }
        $context = $api ? $this->request->getHeaderLine('X-Operation-Context') : ($input['operation_context'] ?? null);
        $media = strtolower(trim(explode(';', $this->request->getHeaderLine('Content-Type'), 2)[0]));
        if (!$api) {
            unset($input['operation_context'], $input['actor'], $input['return_to']);
            unset($input['_csrfToken'], $input['_method']);
        } elseif ($media !== 'application/json' || ($report && !is_int($input['question_version'] ?? null))) {
            throw new BadRequestException('JSONで指定してください。');
        }
        $allowed = [...$target, 'operation_id', 'description', $report ? 'report_type' : 'certification_name'];
        if (array_diff(array_keys($input), $allowed)) {
            throw new BadRequestException('入力項目を確認してください。');
        }
        $service->submit($kind, $input, $token, $auth, $context);
        if ($api) {
            return $this->response->withType('json')->withStringBody(json_encode([
                'data' => ['operation_id' => $input['operation_id'], 'saved' => true],
            ], JSON_THROW_ON_ERROR));
        }
        $this->set(['report' => $report, 'kind' => $kind, 'complete' => true, 'fields' => $input]);

        return $this->render('submission');
    }
}
