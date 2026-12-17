<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\Account\MemberAuthentication;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use App\Service\Release\GuestAdmission;
use App\Service\Release\ReleaseMode;
use Cake\Http\Exception\ForbiddenException;
use Cake\Http\Exception\ServiceUnavailableException;
use Cake\Http\ServerRequest;

final class PracticeActor
{
    private mixed $token;
    private ?int $member;
    private ?string $incarnation;
    private ?string $formActor = null;
    private OperationContext $operations;

    /**
     * @param \Cake\Http\ServerRequest $request Current browser.
     * @param \App\Service\Practice\PracticeCatalog $catalog Catalog connection.
     */
    public function __construct(private readonly ServerRequest $request, private readonly PracticeCatalog $catalog)
    {
        $this->operations = new OperationContext($catalog->connection());
        if (ReleaseMode::guest()) {
            GuestAdmission::requirePermit($catalog->connection());
            $this->token = null;
            $this->member = null;
            $this->incarnation = null;

            return;
        }
        $this->token = $request->getCookie(MemberSessions::COOKIE);
        $auth = $request->getAttribute('memberAuthentication');
        if (!$auth instanceof MemberAuthentication) {
            $auth = (new MemberSessions($catalog->connection()))->authenticate($this->token);
        }
        $this->member = $auth->status === MemberAuthStatus::Anonymous ? null : $auth->requireMember();
        $this->incarnation = $auth->incarnationUuid;
    }

    /** Require a member actor before reading permanent learning history. */
    public function requireMember(): void
    {
        if ($this->member === null) {
            throw new MemberAuthException(MemberAuthStatus::Anonymous);
        }
    }

    /** Resolve practice persistence for the authenticated learner. */
    public function practice(): Practice
    {
        $store = $this->member === null
            ? new GuestStore($this->request, $this->operations)
            : new MemberStore($this->catalog->connection(), $this->member, (string)$this->token, $this->operations);

        return new Practice($store, $this->catalog);
    }

    /** Record successful top-level member exercise views. */
    public function recordView(): void
    {
        if (
            $this->member !== null && is_string($this->token) && $this->request->is('get')
            && !in_array($this->request->getHeaderLine('Sec-Purpose'), ['prefetch', 'prefetch;prerender'], true)
            && $this->request->getHeaderLine('Purpose') !== 'prefetch'
            && in_array($this->request->getHeaderLine('Sec-Fetch-Mode'), ['', 'navigate'], true)
        ) {
            (new MemberSessions($this->catalog->connection()))->touch($this->token, $this->member);
        }
    }

    /** Use a different actor context for each login and guest identity. */
    public function context(): string
    {
        return $this->member === null ? GuestStore::actor($this->request->getCookie(GuestStore::COOKIE))
            : MemberSessions::actorContext($this->token);
    }

    /** Issue the guest context on a form if needed, or return the member form context. */
    public function forForm(?ServerRequest $guestRequest = null): string
    {
        return $this->formActor ??= $this->member === null
            ? GuestStore::forForm($guestRequest ?? $this->request) : $this->context();
    }

    /**
     * Issue a context after the controller has authorized the target.
     *
     * @param array<string,mixed> $input Target fields.
     * @param mixed $id Target identifier.
     * @return array{operation_id:string,operation_context:string,expires_at:string}
     */
    public function issue(string $operation, array $input, mixed $id = null): array
    {
        $subject = $this->subject();
        if ($subject[0] === 'guest') {
            $guest = new GuestStore($this->request);
            try {
                $guest->open(expire: false);
            } finally {
                $guest->abort();
            }
        }

        return $this->issueContext($subject, $operation, $input, $id);
    }

    /**
     * Populate a form already authorized for display, without creating a learning session.
     *
     * @param array<string,mixed> $input Form fields.
     * @param string|null $bookmarkBase Bookmark receipt already read from the owned snapshot.
     * @return array<string,string>
     */
    public function formFields(
        string $operation,
        array $input,
        mixed $id = null,
        ?string $bookmarkBase = null,
    ): array {
        try {
            $issued = $this->issueContext($this->subject($this->formActor), $operation, $input, $id, $bookmarkBase);
        } catch (ServiceUnavailableException | ForbiddenException) {
            return [];
        }

        return [
            $operation === 'answer' ? 'answer_id' : 'operation_id' => $issued['operation_id'],
            'operation_context' => $issued['operation_context'],
        ];
    }

    /**
     * Bind both rendered forms and API contexts to the latest receipt for their bookmark target.
     *
     * @param array{string,string,?string} $subject Resolved learner.
     * @param string $operation Approved operation.
     * @param array<string,mixed> $input Target fields.
     * @param mixed $id Target identifier.
     * @param string|null $bookmarkBase Bookmark receipt already read from the owned snapshot.
     * @return array{operation_id:string,operation_context:string,expires_at:string}
     */
    private function issueContext(
        array $subject,
        string $operation,
        array $input,
        mixed $id,
        ?string $bookmarkBase = null,
    ): array {
        $target = OperationContext::target($operation, $input, $id);
        if (in_array($operation, ['register', 'remove'], true)) {
            $bookmarkBase ??= $this->practice()->bookmarkBase(Practice::code($id));
        }

        return $this->operations->issue($subject, $operation, $target, $bookmarkBase);
    }

    /**
     * Bind an update to the actual authenticated actor, route, target and submitted UUID.
     *
     * @param array<string,mixed> $input Submitted operation fields.
     * @return string|null Signed bookmark base, when present.
     */
    public function authorize(string $operation, array $input, mixed $token, mixed $id = null): ?string
    {
        return $this->operations->authorize(
            $token,
            Practice::uuid($input[$operation === 'answer' ? 'answer_id' : 'operation_id'] ?? null),
            $this->subject(),
            $operation,
            OperationContext::target($operation, $input, $id),
        );
    }

    /** Rate limit API issuance for the current actor without writing learning data. */
    public function limitIssuance(): void
    {
        [$kind, $id] = $this->subject();
        OperationIssuanceLimit::check($kind . ':' . $id, OperationContext::now($this->catalog->connection()));
    }

    /** @return array{string,string,?string} Actor binding, independent of member device. */
    private function subject(?string $guest = null): array
    {
        if ($this->member !== null) {
            return ['member', (string)$this->member, $this->incarnation
                ?? throw new ServiceUnavailableException('会員の登録情報を確認できません。')];
        }

        return ['guest', $guest ?? GuestStore::boundActor($this->request->getCookie(GuestStore::COOKIE))
            ?? throw new ForbiddenException('学習画面を開き直してください。'), null];
    }

    /** Bind the common navigation's logout to this authenticated session. */
    public function logoutContext(): ?string
    {
        return $this->member === null ? null : MemberSessions::browserContext($this->token);
    }
}
