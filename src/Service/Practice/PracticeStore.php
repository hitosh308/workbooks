<?php
declare(strict_types=1);

namespace App\Service\Practice;

/**
 * @phpstan-type HistoryFilter array{certification:string,version:string,mode:string,page:int}
 * @phpstan-type Scope array{ids?:list<string>,operation?:string,write?:bool,overview?:bool,
 *   recentOnly?:bool,overviewExam?:int,history?:HistoryFilter,clearExpiredCookie?:bool,snapshot?:bool,
 *   bookmarkHashes?:array{string,string}}
 */
interface PracticeStore
{
    /**
     * @param bool $create Allow a new guest snapshot.
     * @param bool $expire Persist expiration for guest sessions.
     * @param Scope $scope Storage scope and guest cookie handling.
     * @return array<string,mixed>|null
     */
    public function open(bool $create = false, bool $expire = true, array $scope = []): ?array;

    /** @param array<string,mixed> $data Practice state to persist. */
    public function save(array $data, bool $touch = true): void;

    /** Release any unsaved state and the operation lock. */
    public function abort(): void;
}
