<?php
declare(strict_types=1);

use Cake\Event\EventManager;

// Loaded only by the isolated REV-02 server to simulate a post-save response failure.
if (
    getenv('APP_ENV') === 'dev004-isolated'
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_SERVER['HTTP_X_REV02_TEST_FAULT'] ?? '') === 'after-answer'
    && preg_match('~\A/api/v1/learning-sessions/[a-f0-9-]{36}/answers\z~', $_SERVER['REQUEST_URI'] ?? '')
) {
    require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

    EventManager::instance()->on('Controller.shutdown', static function (): never {
        throw new RuntimeException('Injected failure before delivering the saved answer response.');
    });
}
