<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$dataFile = __DIR__ . DIRECTORY_SEPARATOR . 'leaderboard_data.json';

function respond(int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function clean_text(string $val, int $maxLen): string {
    $val = trim(strip_tags($val));
    if (function_exists('mb_substr')) {
        return mb_substr($val, 0, $maxLen, 'UTF-8');
    }
    return substr($val, 0, $maxLen);
}

$fp = fopen($dataFile, 'c+');
if ($fp === false) {
    respond(500, ['ok' => false, 'error' => 'Cannot access leaderboard storage']);
}

if (!flock($fp, LOCK_EX)) {
    fclose($fp);
    respond(500, ['ok' => false, 'error' => 'Could not lock leaderboard storage']);
}

rewind($fp);
$raw = stream_get_contents($fp);
$players = [];
if ($raw !== false && trim($raw) !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $players = $decoded;
    }
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST') {
    $bodyRaw = file_get_contents('php://input');
    $input = json_decode($bodyRaw ?: '', true);
    if (!is_array($input)) {
        flock($fp, LOCK_UN);
        fclose($fp);
        respond(400, ['ok' => false, 'error' => 'Invalid JSON payload']);
    }

    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($input['id'] ?? ''));
    $id = substr($id, 0, 48);
    $name = clean_text((string)($input['name'] ?? ''), 16);
    $avatar = clean_text((string)($input['avatar'] ?? '🦊'), 8);
    if ($avatar === '') $avatar = '🦊';
    $bestScore = max(0, (int)($input['bestScore'] ?? 0));
    $level = max(1, (int)($input['level'] ?? 1));

    if ($id !== '' && $name !== '' && strcasecmp($name, 'Guest') !== 0) {
        $found = false;
        foreach ($players as &$p) {
            if (($p['id'] ?? '') === $id) {
                $p['name'] = $name;
                $p['avatar'] = $avatar;
                $p['bestScore'] = max((int)($p['bestScore'] ?? 0), $bestScore);
                $p['level'] = max((int)($p['level'] ?? 1), $level);
                $p['updatedAt'] = time();
                $found = true;
                break;
            }
        }
        unset($p);

        if (!$found) {
            $players[] = [
                'id' => $id,
                'name' => $name,
                'avatar' => $avatar,
                'bestScore' => $bestScore,
                'level' => $level,
                'updatedAt' => time(),
            ];
        }

        usort($players, function (array $a, array $b): int {
            $scoreCmp = ((int)($b['bestScore'] ?? 0)) <=> ((int)($a['bestScore'] ?? 0));
            if ($scoreCmp !== 0) return $scoreCmp;
            return ((int)($b['level'] ?? 1)) <=> ((int)($a['level'] ?? 1));
        });

        // Keep top 200 entries
        $players = array_slice($players, 0, 200);

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($players, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        fflush($fp);
    }
} else {
    usort($players, function (array $a, array $b): int {
        $scoreCmp = ((int)($b['bestScore'] ?? 0)) <=> ((int)($a['bestScore'] ?? 0));
        if ($scoreCmp !== 0) return $scoreCmp;
        return ((int)($b['level'] ?? 1)) <=> ((int)($a['level'] ?? 1));
    });
}

flock($fp, LOCK_UN);
fclose($fp);

respond(200, [
    'ok' => true,
    'players' => array_slice($players, 0, 100),
]);
