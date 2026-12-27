<?php
// Shared multi-user account storage/session helpers for My Workbench.
// All account data lives OUTSIDE the web root:
//   dirname(__DIR__) . '/workbench-users/'
//     users.json       users + invite-code hashes
//     sessions.json    session-token hashes
//     ratelimit.json   login/register attempt counters
//     bootstrap.json   hash of the one-time bootstrap invite (first admin)
//     data/<userId>.json   per-user workbench sync payload
// This file is deployed to public_html next to account.php/auth.php, but the
// auth.php gatekeeper never serves .php files as downloads, and direct web
// access to this file only executes it (it produces no output).

function wb_storage_dir() {
    return dirname(__DIR__) . '/workbench-users';
}

function wb_data_dir() {
    return wb_storage_dir() . '/data';
}

function wb_ensure_storage() {
    foreach (array(wb_storage_dir(), wb_data_dir()) as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir)) {
            @chmod($dir, 0700);
        }
    }
    return is_dir(wb_storage_dir()) && is_writable(wb_storage_dir());
}

function wb_read_json_file($path, $default) {
    if (!is_file($path)) {
        return $default;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $default;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $default;
}

// Atomic write: temp file in the same directory + rename, mode 0600.
// Callers doing read-modify-write must hold wb_with_lock().
function wb_write_json_file($path, $data) {
    wb_ensure_storage();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
        @chmod($dir, 0700);
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(8)) . '.json';
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0600);
    return true;
}

// Serialize all account-store mutations with an exclusive file lock.
function wb_with_lock($fn) {
    wb_ensure_storage();
    $lockPath = wb_storage_dir() . '/.lock';
    $handle = @fopen($lockPath, 'c');
    if ($handle === false) {
        return $fn();
    }
    @chmod($lockPath, 0600);
    flock($handle, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function wb_store_path() {
    return wb_storage_dir() . '/users.json';
}

function wb_load_store() {
    $store = wb_read_json_file(wb_store_path(), array('users' => array(), 'invites' => array()));
    if (!isset($store['users']) || !is_array($store['users'])) {
        $store['users'] = array();
    }
    if (!isset($store['invites']) || !is_array($store['invites'])) {
        $store['invites'] = array();
    }
    return $store;
}

function wb_save_store($store) {
    return wb_write_json_file(wb_store_path(), $store);
}

function wb_sessions_path() {
    return wb_storage_dir() . '/sessions.json';
}

function wb_load_sessions() {
    $data = wb_read_json_file(wb_sessions_path(), array('sessions' => array()));
    if (!isset($data['sessions']) || !is_array($data['sessions'])) {
        $data['sessions'] = array();
    }
    return $data;
}

function wb_save_sessions($data) {
    return wb_write_json_file(wb_sessions_path(), $data);
}

function wb_session_cookie_name() {
    return 'wb_session';
}

// "Remember me" sessions last 30 days (sliding, see wb_refresh_session()).
// Non-remember sessions get a browser-session cookie and a 1-day server TTL.
function wb_session_ttl($remember = true) {
    return $remember ? 30 * 24 * 3600 : 24 * 3600;
}

function wb_set_session_cookie($token, $remember = true) {
    setcookie(wb_session_cookie_name(), $token, array(
        'expires' => $remember ? time() + wb_session_ttl(true) : 0,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ));
}

function wb_clear_session_cookie() {
    setcookie(wb_session_cookie_name(), '', array(
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ));
}

// Create a session for $userId, store only the token hash, set the cookie.
// Must be called under wb_with_lock() when combined with other mutations,
// or it takes the lock itself when $alreadyLocked is false.
function wb_create_session_locked($userId, $remember = true) {
    $token = bin2hex(random_bytes(32));
    $data = wb_load_sessions();
    $now = time();
    // Prune expired sessions opportunistically.
    $data['sessions'] = array_values(array_filter($data['sessions'], function ($s) use ($now) {
        return isset($s['expires_at']) && (int)$s['expires_at'] > $now;
    }));
    $data['sessions'][] = array(
        'token_hash' => hash('sha256', $token),
        'user_id' => $userId,
        'created_at' => $now,
        'expires_at' => $now + wb_session_ttl($remember),
        'remember' => $remember ? 1 : 0,
    );
    wb_save_sessions($data);
    wb_set_session_cookie($token, $remember);
    return $token;
}

function wb_find_user_by_id($store, $userId) {
    foreach ($store['users'] as $user) {
        if (isset($user['id']) && $user['id'] === $userId) {
            return $user;
        }
    }
    return null;
}

function wb_find_user_by_name($store, $username) {
    $needle = strtolower($username);
    foreach ($store['users'] as $user) {
        if (isset($user['username']) && strtolower($user['username']) === $needle) {
            return $user;
        }
    }
    return null;
}

// Resolve the current session cookie to a user record, or null.
function wb_current_user() {
    if (empty($_COOKIE[wb_session_cookie_name()]) || !is_string($_COOKIE[wb_session_cookie_name()])) {
        return null;
    }
    $tokenHash = hash('sha256', $_COOKIE[wb_session_cookie_name()]);
    $data = wb_load_sessions();
    $now = time();
    foreach ($data['sessions'] as $session) {
        if (!isset($session['token_hash']) || !hash_equals($session['token_hash'], $tokenHash)) {
            continue;
        }
        if (!isset($session['expires_at']) || (int)$session['expires_at'] <= $now) {
            return null;
        }
        $store = wb_load_store();
        return wb_find_user_by_id($store, isset($session['user_id']) ? $session['user_id'] : '');
    }
    return null;
}

// Sliding renewal for remember-me sessions (legacy sessions without the
// 'remember' flag count as remember-me): when less than 29 days remain,
// extend server expiry to now+30d and re-issue the cookie. Never shortens
// a longer-lived legacy session. Returns the current user or null.
function wb_refresh_session() {
    if (empty($_COOKIE[wb_session_cookie_name()]) || !is_string($_COOKIE[wb_session_cookie_name()])) {
        return null;
    }
    $token = $_COOKIE[wb_session_cookie_name()];
    $tokenHash = hash('sha256', $token);
    return wb_with_lock(function () use ($token, $tokenHash) {
        $data = wb_load_sessions();
        $now = time();
        foreach ($data['sessions'] as $i => $session) {
            if (!isset($session['token_hash']) || !hash_equals($session['token_hash'], $tokenHash)) {
                continue;
            }
            if (!isset($session['expires_at']) || (int)$session['expires_at'] <= $now) {
                return null;
            }
            $remember = !isset($session['remember']) || !empty($session['remember']);
            if ($remember && (int)$session['expires_at'] < $now + wb_session_ttl(true) - 86400) {
                $data['sessions'][$i]['expires_at'] = $now + wb_session_ttl(true);
                $data['sessions'][$i]['remember'] = 1;
                wb_save_sessions($data);
                wb_set_session_cookie($token, true);
            }
            $store = wb_load_store();
            return wb_find_user_by_id($store, isset($session['user_id']) ? $session['user_id'] : '');
        }
        return null;
    });
}

function wb_is_admin_session() {
    $user = wb_current_user();
    return $user !== null && isset($user['role']) && $user['role'] === 'admin';
}

function wb_public_user($user) {
    if ($user === null) {
        return null;
    }
    return array(
        'username' => $user['username'],
        'role' => isset($user['role']) ? $user['role'] : 'user',
    );
}

// Invite codes: grouped, unambiguous alphabet; only the SHA-256 hash of the
// normalized code (uppercase, separators stripped) is ever stored.
function wb_normalize_invite($code) {
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$code));
}

function wb_invite_hash($code) {
    return hash('sha256', wb_normalize_invite($code));
}

function wb_generate_invite_code() {
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $groups = array();
    for ($g = 0; $g < 3; $g++) {
        $group = '';
        for ($i = 0; $i < 4; $i++) {
            $group .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $groups[] = $group;
    }
    return implode('-', $groups);
}

// Simple fixed-window rate limiter persisted in ratelimit.json.
// Returns true when the attempt is allowed (and records it).
function wb_rate_limit_allow($key, $limit, $windowSeconds) {
    return wb_with_lock(function () use ($key, $limit, $windowSeconds) {
        $path = wb_storage_dir() . '/ratelimit.json';
        $data = wb_read_json_file($path, array());
        $now = time();
        $bucketKey = hash('sha256', $key);
        $hits = array();
        if (isset($data[$bucketKey]) && is_array($data[$bucketKey])) {
            foreach ($data[$bucketKey] as $ts) {
                if ((int)$ts > $now - $windowSeconds) {
                    $hits[] = (int)$ts;
                }
            }
        }
        if (count($hits) >= $limit) {
            $data[$bucketKey] = $hits;
            wb_write_json_file($path, $data);
            return false;
        }
        $hits[] = $now;
        $data[$bucketKey] = $hits;
        // Keep the file bounded: drop stale buckets.
        foreach ($data as $k => $v) {
            if (!is_array($v) || count($v) === 0 || max(array_map('intval', $v)) <= $now - 86400) {
                unset($data[$k]);
            }
        }
        wb_write_json_file($path, $data);
        return true;
    });
}

function wb_client_ip() {
    return isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : 'unknown';
}
