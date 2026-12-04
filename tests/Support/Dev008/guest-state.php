<?php
declare(strict_types=1);

use Cake\Utility\Text;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'dev004-isolated') {
    exit(2);
}
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$path = realpath($argv[1]);
$directory = realpath(dirname(__DIR__, 3) . '/tmp/sessions/guest-practice');
if ($path === false || dirname($path) !== $directory || !preg_match('/^sess_[a-f0-9]+$/D', basename($path))) {
    exit(2);
}
session_start(['save_path' => sys_get_temp_dir(), 'use_cookies' => 0]);
if (!session_decode(file_get_contents($path))) {
    exit(2);
}
$data = &$_SESSION['GuestLearning'];
if (($argv[2] ?? '') === 'preferences') {
    $preferences = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    foreach ($preferences as $exam => $value) {
        if ($value === null) {
            unset($data['preferences'][$exam], $data['item_revisions']['preferences'][$exam]);
        } else {
            $data['preferences'][$exam] = $value;
            $data['item_revisions']['preferences'][$exam] = Text::uuid();
        }
    }
    $data['snapshot_id'] = Text::uuid();
    file_put_contents($path, session_encode());
}
if (($argv[2] ?? '') === 'fill-history') {
    if (!$data['sessions'] || isset($data['sessions'][$argv[3]])) {
        exit(2);
    }
    $data['sessions'][$argv[3]] = [
        'id' => $argv[3], 'mode' => 'PRACTICE', 'status' => 'COMPLETED',
        'ended_at' => 1, 'answers' => array_fill(1, 500, ['fixture' => true]),
    ];
    $data['snapshot_id'] = Text::uuid();
    file_put_contents($path, session_encode());
}
echo json_encode($data, JSON_THROW_ON_ERROR);
session_destroy();
