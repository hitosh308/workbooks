<?php
declare(strict_types=1);

namespace App\Poc02;

use Cake\Http\Session;

final class NativeGuestSession extends Session
{
    /** Use the explicit guest handler in both HTTP and CLI integration runs. */
    public function __construct(array $config)
    {
        parent::__construct($config);

        // CakePHP's CLI session normally bypasses the handler and stores only in memory.
        $this->_isCLI = false;
    }
}
