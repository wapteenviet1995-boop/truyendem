<?php
declare(strict_types=1);

/*
 * Lightweight file-backed login throttling. Uses REMOTE_ADDR only (never trust
 * forwarded headers) and the system temp directory, so no database changes are
 * required. If the host disables temp-file writes, authentication remains
 * available and the limiter fails open rather than locking out every user.
 */
function td_login_limit_path(string $scope, string $identity): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $key = hash('sha256', $scope . "\0" . $ip . "\0" . strtolower(trim($identity)));
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'truyendem-auth-' . $key . '.json';
}

function td_login_limit_update(string $scope, string $identity, int $maxAttempts, int $windowSeconds, bool $recordFailure): int {
    $path = td_login_limit_path($scope, $identity);
    $handle = @fopen($path, 'c+');
    if (!$handle) {
        return 0;
    }

    $remaining = 0;
    if (@flock($handle, LOCK_EX)) {
        rewind($handle);
        $raw = stream_get_contents($handle);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $attempts = is_array($decoded) ? $decoded : [];
        $now = time();
        $attempts = array_values(array_filter($attempts, static function ($stamp) use ($now, $windowSeconds): bool {
            return is_numeric($stamp) && (int)$stamp > ($now - $windowSeconds);
        }));

        if ($recordFailure) {
            $attempts[] = $now;
        }

        if (count($attempts) >= $maxAttempts) {
            $oldest = (int)$attempts[0];
            $remaining = max(1, $windowSeconds - ($now - $oldest));
        }

        rewind($handle);
        ftruncate($handle, 0);
        fwrite($handle, json_encode($attempts));
        fflush($handle);
        flock($handle, LOCK_UN);
    }

    fclose($handle);
    return $remaining;
}

function td_login_limit_check(string $scope, string $identity, int $maxAttempts = 5, int $windowSeconds = 900): int {
    return td_login_limit_update($scope, $identity, $maxAttempts, $windowSeconds, false);
}

function td_login_limit_fail(string $scope, string $identity, int $maxAttempts = 5, int $windowSeconds = 900): int {
    return td_login_limit_update($scope, $identity, $maxAttempts, $windowSeconds, true);
}

function td_login_limit_clear(string $scope, string $identity): void {
    td_login_limit_update($scope, $identity, 5, 900, false);
    $path = td_login_limit_path($scope, $identity);
    $handle = @fopen($path, 'c+');
    if ($handle) {
        if (@flock($handle, LOCK_EX)) {
            ftruncate($handle, 0);
            fwrite($handle, '[]');
            fflush($handle);
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
}
