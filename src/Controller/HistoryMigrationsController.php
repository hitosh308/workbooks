<?php
declare(strict_types=1);

namespace App\Controller;

use App\Service\Account\MemberSessions;
use App\Service\Practice\HistoryMigration;
use App\Service\Practice\Practice;
use App\Service\Practice\PracticeCatalog;
use Cake\Http\Exception\BadRequestException;
use Cake\Http\Exception\ConflictException;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\GoneException;
use Cake\Http\Exception\NotFoundException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\Response;

final class HistoryMigrationsController extends AppController
{
    /** Offer explicit consent and preserve the existing public return path. */
    public function index(): Response
    {
        $this->request->allowMethod(['get']);
        $returnTo = MemberAccessController::returnPath($this->request->getQuery('return_to'));
        $migration = $this->migration();
        try {
            $preview = $migration->preview();
        } catch (GoneException | NotFoundException) {
            return $this->response->withStatus(303)->withLocation($returnTo);
        }
        if (!$preview['eligible']) {
            return $this->response->withStatus(303)->withLocation($returnTo);
        }
        $this->set([
            'preview' => $preview, 'operation' => $migration->issue($preview['snapshot_id']),
            'returnTo' => $returnTo, 'actorContext' => $this->actorContext(),
        ]);

        return $this->render();
    }

    /** Handle the SSR form and keep the original operation available after an uncertain result. */
    public function confirm(): Response
    {
        $this->request->allowMethod(['post']);
        $returnTo = MemberAccessController::returnPath($this->request->getData('return_to'));
        if ($this->request->getData('consent') !== 'true') {
            throw new BadRequestException('履歴の引き継ぎには同意が必要です。');
        }
        $snapshot = Practice::uuid($this->request->getData('snapshot_id'));
        $operation = Practice::uuid($this->request->getData('operation_id'));
        $context = $this->request->getData('operation_context');
        try {
            $result = $this->migration()->execute($snapshot, $operation, $context);
        } catch (ConflictException $error) {
            $this->set(['returnTo' => $returnTo, 'conflict' => $error->getMessage()]);
            $this->setResponse($this->response->withStatus(409));

            return $this->render('index');
        } catch (ServiceUnavailableException $error) {
            $this->set([
                'preview' => ['snapshot_id' => $snapshot],
                'operation' => ['operation_id' => $operation, 'operation_context' => $context],
                'returnTo' => $returnTo, 'actorContext' => $this->actorContext(),
                'retry' => $error->getMessage(),
            ]);
            $this->setResponse($this->response->withStatus(503));

            return $this->render('index');
        }

        if ($result['guest_cleanup_pending']) {
            $this->set([
                'preview' => ['snapshot_id' => $snapshot], 'result' => $result,
                'operation' => ['operation_id' => $operation, 'operation_context' => $context],
                'returnTo' => $returnTo, 'actorContext' => $this->actorContext(),
                'retry' => '引き継ぎは完了しました。元のゲスト履歴の消去を再試行できます。',
            ]);

            return $this->render('index');
        }

        return $this->response->withStatus(303)->withLocation('/account/history-migration/' . $result['migration_id']);
    }

    /** Render the durable result, including after an expired guest Session. */
    public function completed(string $id): Response
    {
        $this->request->allowMethod(['get']);
        $this->set('result', $this->migration()->result(Practice::uuid($id)));

        return $this->render();
    }

    /** API15. */
    public function preview(): Response
    {
        $this->request->allowMethod(['get']);
        $migration = $this->migration();
        $this->checkActor();
        $data = $migration->preview();
        unset($data['paused'], $data['preferences']);

        return $this->json($data);
    }

    /** API16. */
    public function execute(): Response
    {
        $this->request->allowMethod(['post']);
        $migration = $this->migration();
        if ($this->request->getHeaderLine('X-CSRF-Token') === '') {
            throw new ForbiddenException();
        }
        if (strtolower(trim(explode(';', $this->request->contentType() ?? '', 2)[0])) !== 'application/json') {
            throw new BadRequestException('JSONで送信してください。');
        }
        $input = $this->request->getParsedBody();
        if (!is_array($input) || count($input) !== 3 || ($input['consent'] ?? null) !== true) {
            throw new BadRequestException('履歴の引き継ぎには同意が必要です。');
        }

        return $this->json($migration->execute(
            Practice::uuid($input['snapshot_id'] ?? null),
            Practice::uuid($input['operation_id'] ?? null),
            $this->request->getHeaderLine('X-Actor-Context'),
        ));
    }

    /** API17. */
    public function result(string $id): Response
    {
        $this->request->allowMethod(['get']);
        $migration = $this->migration();
        $this->checkActor();

        return $this->json($migration->result(Practice::uuid($id)));
    }

    /** Resolve migration requests only through the explicit routes. */
    private function migration(): HistoryMigration
    {
        if (
            !preg_match(
                '~\A/(?:account/history-migration|api/v1/history-migrations)(?:/[^/]+)?\z~',
                $this->request->getPath(),
            )
        ) {
            throw new NotFoundException();
        }

        $cookie = $this->request->getCookie(MemberSessions::COOKIE);
        $this->set('memberLogoutContext', MemberSessions::browserContext($cookie));

        return new HistoryMigration((new PracticeCatalog($this->getTableLocator()))->connection(), $this->request);
    }

    /** Return the current signed-in browser binding for read-only API requests. */
    private function actorContext(): string
    {
        return MemberSessions::actorContext($this->request->getCookie(MemberSessions::COOKIE));
    }

    /** Reject read requests issued for a different signed-in browser. */
    private function checkActor(): void
    {
        if (!hash_equals($this->actorContext(), $this->request->getHeaderLine('X-Actor-Context'))) {
            throw new ForbiddenException();
        }
    }

    /** @param array<string,mixed> $data Successful public response. */
    private function json(array $data): Response
    {
        return $this->response->withType('json')->withStringBody(json_encode(['data' => $data], JSON_THROW_ON_ERROR));
    }
}
