<?php
// My Workbench multi-user account API (JSON).
// Actions (account.php?action=...):
//   POST register         {username, password, invite, remember?}
//   POST login            {username, password, remember?}
//   POST logout
//   GET  me
//   GET  data             -> {ok, payload|null}
//   PUT  data             sync payload (<= 2MB)
//   POST change-password  {old_password, new_password}
//   POST admin-invite     (admin) create invite, plaintext returned once
//   GET  admin-invites    (admin) unused invite count
// All POST/PUT requests must send header "X-Workbench: 1" (CSRF guard on
// top of the SameSite=Lax session cookie).
require __DIR__ . '/account-lib.php';

function api_out($status, $body) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error($status, $message) {
    api_out($status, array('ok' => false, 'error' => $message));
}

function api_require_csrf_header() {
    $header = isset($_SERVER['HTTP_X_WORKBENCH']) ? (string)$_SERVER['HTTP_X_WORKBENCH'] : '';
    if ($header !== '1') {
        api_error(403, '请求被拒绝，请刷新页面后重试。');
    }
}

function api_read_json_body($maxBytes) {
    $raw = file_get_contents('php://input');
    if ($raw === false) {
        $raw = '';
    }
    if (strlen($raw) > $maxBytes) {
        api_error(413, '数据太大，已超过 2MB 上限。');
    }
    if (trim($raw) === '') {
        return array();
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        api_error(400, '请求格式不正确。');
    }
    return $decoded;
}

function api_require_user() {
    $user = wb_current_user();
    if ($user === null) {
        api_error(401, '请先登录。');
    }
    return $user;
}

function api_require_admin() {
    $user = api_require_user();
    if (!isset($user['role']) || $user['role'] !== 'admin') {
        api_error(403, '只有管理员可以这样做。');
    }
    return $user;
}

if (!wb_ensure_storage()) {
    api_error(500, '服务器账号存储未就绪，请联系管理员。');
}

$action = isset($_GET['action']) ? (string)$_GET['action'] : '';
$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

if ($action === 'me') {
    if ($method !== 'GET') {
        api_error(405, '方法不正确。');
    }
    // Sliding renewal: keeps remember-me logins alive across visits.
    api_out(200, array('ok' => true, 'user' => wb_public_user(wb_refresh_session())));
}

if ($action === 'register') {
    if ($method !== 'POST') {
        api_error(405, '方法不正确。');
    }
    api_require_csrf_header();
    if (!wb_rate_limit_allow('register:' . wb_client_ip(), 10, 3600)) {
        api_error(429, '注册尝试太频繁，请稍后再试。');
    }
    $body = api_read_json_body(65536);
    $username = isset($body['username']) ? trim((string)$body['username']) : '';
    $password = isset($body['password']) ? (string)$body['password'] : '';
    $invite = isset($body['invite']) ? trim((string)$body['invite']) : '';
    $remember = !isset($body['remember']) || !empty($body['remember']);
    if (!preg_match('/^[A-Za-z0-9_]{3,24}$/', $username)) {
        api_error(400, '用户名需为 3–24 位字母、数字或下划线。');
    }
    if (strlen($password) < 8) {
        api_error(400, '密码至少需要 8 位。');
    }
    if ($invite === '') {
        api_error(400, '注册需要邀请码。');
    }

    $result = wb_with_lock(function () use ($username, $password, $invite, $remember) {
        $store = wb_load_store();
        if (wb_find_user_by_name($store, $username) !== null) {
            return array(409, '这个用户名已被占用，请换一个。');
        }
        $inviteHash = wb_invite_hash($invite);
        $role = 'user';
        if (count($store['users']) === 0) {
            // Bootstrap: the very first account must use the bootstrap invite
            // whose hash lives outside the web root, and becomes admin.
            $bootstrap = wb_read_json_file(wb_storage_dir() . '/bootstrap.json', array());
            if (empty($bootstrap['invite_hash']) || !is_string($bootstrap['invite_hash'])) {
                return array(503, '账号系统尚未初始化，请先完成服务器引导设置。');
            }
            if (!hash_equals($bootstrap['invite_hash'], $inviteHash)) {
                return array(403, '邀请码不正确或已被使用。');
            }
            $role = 'admin';
        } else {
            $matched = -1;
            foreach ($store['invites'] as $i => $record) {
                if (!empty($record['used_at'])) {
                    continue;
                }
                if (isset($record['hash']) && hash_equals($record['hash'], $inviteHash)) {
                    $matched = $i;
                    break;
                }
            }
            if ($matched < 0) {
                return array(403, '邀请码不正确或已被使用。');
            }
            $store['invites'][$matched]['used_at'] = time();
            $store['invites'][$matched]['used_by'] = $username;
        }
        $user = array(
            'id' => bin2hex(random_bytes(16)),
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => time(),
        );
        $store['users'][] = $user;
        if (!wb_save_store($store)) {
            return array(500, '注册失败，请稍后再试。');
        }
        wb_create_session_locked($user['id'], $remember);
        return array(200, $user);
    });
    if ($result[0] !== 200) {
        api_error($result[0], $result[1]);
    }
    api_out(200, array('ok' => true, 'user' => wb_public_user($result[1])));
}

if ($action === 'login') {
    if ($method !== 'POST') {
        api_error(405, '方法不正确。');
    }
    api_require_csrf_header();
    $body = api_read_json_body(65536);
    $username = isset($body['username']) ? trim((string)$body['username']) : '';
    $password = isset($body['password']) ? (string)$body['password'] : '';
    $remember = !isset($body['remember']) || !empty($body['remember']);
    if (!wb_rate_limit_allow('login:' . wb_client_ip() . ':' . strtolower($username), 20, 900)) {
        api_error(429, '登录尝试太频繁，请 15 分钟后再试。');
    }
    $store = wb_load_store();
    $user = wb_find_user_by_name($store, $username);
    if ($user === null) {
        // Burn a verify against a throwaway hash to blunt timing probing.
        password_verify($password, password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT));
        api_error(401, '用户名或密码不正确。');
    }
    if (!password_verify($password, $user['password_hash'])) {
        api_error(401, '用户名或密码不正确。');
    }
    wb_with_lock(function () use ($user, $remember) {
        wb_create_session_locked($user['id'], $remember);
    });
    api_out(200, array('ok' => true, 'user' => wb_public_user($user)));
}

if ($action === 'logout') {
    if ($method !== 'POST') {
        api_error(405, '方法不正确。');
    }
    api_require_csrf_header();
    if (!empty($_COOKIE[wb_session_cookie_name()])) {
        $tokenHash = hash('sha256', (string)$_COOKIE[wb_session_cookie_name()]);
        wb_with_lock(function () use ($tokenHash) {
            $data = wb_load_sessions();
            $data['sessions'] = array_values(array_filter($data['sessions'], function ($s) use ($tokenHash) {
                return !isset($s['token_hash']) || !hash_equals($s['token_hash'], $tokenHash);
            }));
            wb_save_sessions($data);
        });
    }
    wb_clear_session_cookie();
    api_out(200, array('ok' => true, 'user' => null));
}

if ($action === 'data') {
    $user = api_require_user();
    $path = wb_data_dir() . '/' . $user['id'] . '.json';
    if ($method === 'GET') {
        $payload = is_file($path) ? wb_read_json_file($path, null) : null;
        api_out(200, array('ok' => true, 'payload' => $payload));
    }
    if ($method === 'PUT') {
        api_require_csrf_header();
        $payload = api_read_json_body(2 * 1024 * 1024);
        if (!isset($payload['data']) || !is_array($payload['data'])
            || !isset($payload['updatedAt']) || !is_numeric($payload['updatedAt'])) {
            api_error(400, '同步数据格式不正确。');
        }
        $saved = wb_with_lock(function () use ($path, $payload) {
            return wb_write_json_file($path, $payload);
        });
        if (!$saved) {
            api_error(500, '同步保存失败，请稍后再试。');
        }
        api_out(200, array('ok' => true, 'updatedAt' => $payload['updatedAt']));
    }
    api_error(405, '方法不正确。');
}

if ($action === 'change-password') {
    if ($method !== 'POST') {
        api_error(405, '方法不正确。');
    }
    api_require_csrf_header();
    $user = api_require_user();
    if (!wb_rate_limit_allow('change-password:' . $user['id'], 10, 900)) {
        api_error(429, '尝试太频繁，请稍后再试。');
    }
    $body = api_read_json_body(65536);
    $old = isset($body['old_password']) ? (string)$body['old_password'] : '';
    $new = isset($body['new_password']) ? (string)$body['new_password'] : '';
    if (strlen($new) < 8) {
        api_error(400, '新密码至少需要 8 位。');
    }
    if (!password_verify($old, $user['password_hash'])) {
        api_error(401, '当前密码不正确。');
    }
    $currentTokenHash = !empty($_COOKIE[wb_session_cookie_name()])
        ? hash('sha256', (string)$_COOKIE[wb_session_cookie_name()]) : '';
    wb_with_lock(function () use ($user, $new, $currentTokenHash) {
        $store = wb_load_store();
        foreach ($store['users'] as $i => $record) {
            if ($record['id'] === $user['id']) {
                $store['users'][$i]['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
            }
        }
        wb_save_store($store);
        // Invalidate the user's other sessions, keep the current one.
        $data = wb_load_sessions();
        $data['sessions'] = array_values(array_filter($data['sessions'], function ($s) use ($user, $currentTokenHash) {
            if (!isset($s['user_id']) || $s['user_id'] !== $user['id']) {
                return true;
            }
            return isset($s['token_hash']) && hash_equals($s['token_hash'], $currentTokenHash);
        }));
        wb_save_sessions($data);
    });
    api_out(200, array('ok' => true));
}

if ($action === 'admin-invite' || $action === 'admin-invites') {
    $admin = api_require_admin();
    if ($method === 'GET') {
        $store = wb_load_store();
        $unused = 0;
        foreach ($store['invites'] as $record) {
            if (empty($record['used_at'])) {
                $unused++;
            }
        }
        api_out(200, array('ok' => true, 'unused' => $unused));
    }
    if ($method === 'POST') {
        api_require_csrf_header();
        $code = wb_generate_invite_code();
        $unused = wb_with_lock(function () use ($admin, $code) {
            $store = wb_load_store();
            $store['invites'][] = array(
                'hash' => wb_invite_hash($code),
                'created_by' => $admin['username'],
                'created_at' => time(),
                'used_at' => null,
                'used_by' => null,
            );
            wb_save_store($store);
            $count = 0;
            foreach ($store['invites'] as $record) {
                if (empty($record['used_at'])) {
                    $count++;
                }
            }
            return $count;
        });
        // Plaintext is returned exactly once; only its hash is stored.
        api_out(200, array('ok' => true, 'invite' => $code, 'unused' => $unused));
    }
    api_error(405, '方法不正确。');
}

api_error(404, '未知操作。');
