<?php
declare(strict_types=1);

namespace App\Service\Practice;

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
        $this->member = (new MemberSessions($catalog->connection()))->member($this->token);
    }

    /** Resolve practice persistence for the authenticated learner. */
    public function practice(): Practice
    {
        $store = $this->member === null
            ? new GuestStore($this->request)
            : new MemberStore($this->catalog->connection(), $this->member, (string)$this->token);

        return new Practice($store, $this->catalog);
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
}
