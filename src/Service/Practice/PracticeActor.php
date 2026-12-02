<?php
declare(strict_types=1);

namespace App\Service\Practice;

use App\Service\Account\MemberAuthentication;
use App\Service\Account\MemberAuthException;
use App\Service\Account\MemberAuthStatus;
use App\Service\Account\MemberSessions;
use Cake\Http\ServerRequest;
use Cake\Utility\Security;

final class PracticeActor
{
    private mixed $token;
    private ?int $member;

    /**
     * @param \Cake\Http\ServerRequest $request Current browser.
     * @param \App\Service\Practice\PracticeCatalog $catalog Catalog connection.
     */
    public function __construct(private readonly ServerRequest $request, private readonly PracticeCatalog $catalog)
    {
        $this->token = $request->getCookie(MemberSessions::COOKIE);
        $auth = $request->getAttribute('memberAuthentication');
        if (!$auth instanceof MemberAuthentication) {
            $auth = (new MemberSessions($catalog->connection()))->authenticate($this->token);
        }
        $this->member = $auth->status === MemberAuthStatus::Anonymous ? null : $auth->requireMember();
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
            ? new GuestStore($this->request)
            : new MemberStore($this->catalog->connection(), $this->member, (string)$this->token);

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
            : hash_hmac('sha256', 'member-practice:' . $this->token, Security::getSalt());
    }

    /** Issue the guest context on a form if needed, or return the member form context. */
    public function forForm(?ServerRequest $guestRequest = null): string
    {
        return $this->member === null ? GuestStore::forForm($guestRequest ?? $this->request) : $this->context();
    }

    /** Bind the common navigation's logout to this authenticated session. */
    public function logoutContext(): ?string
    {
        return $this->member === null ? null : MemberSessions::browserContext($this->token);
    }
}
