<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Core\AppException;
use App\Core\Crypto;
use App\Core\Database;
use App\Http\Middleware\RateLimitMiddleware;
use App\Support\IpHelper;

final class AdminAuthService
{
    private const LOGIN_MAX_ATTEMPTS = 10;
    private const LOGIN_WINDOW_SECONDS = 900;

    private Database $db;
    private LogService $logs;
    private AuditLogService $auditLogs;
    private RateLimitMiddleware $rateLimiter;

    public function __construct(
        ?Database $db = null,
        ?LogService $logs = null,
        ?AuditLogService $auditLogs = null,
        ?RateLimitMiddleware $rateLimiter = null
    ) {
        $this->db = $db ?? Database::getInstance();
        $this->logs = $logs ?? new LogService($this->db);
        $this->auditLogs = $auditLogs ?? new AuditLogService($this->db);
        $this->rateLimiter = $rateLimiter ?? new RateLimitMiddleware($this->db);
    }

    /**
     * @return array{token: string, csrfToken: string, user: array{id: string, username: string, role: string}}
     */
    public function login(string $username, string $password, string $clientIp): array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            throw new AppException('INVALID_CREDENTIALS', '请输入用户名和密码');
        }

        $ipHash = Crypto::hashIp($clientIp);
        $this->rateLimiter->consumeFixedWindow(
            "admin_login:{$ipHash}",
            self::LOGIN_MAX_ATTEMPTS,
            self::LOGIN_WINDOW_SECONDS,
            '登录尝试过于频繁，请15分钟后再试'
        );

        $user = $this->db->fetchOne(
            'SELECT id, username, password_hash, role, enabled FROM admin_users WHERE username = ? LIMIT 1',
            [$username]
        );

        if ($user === null) {
            throw new AppException('INVALID_CREDENTIALS', '用户名或密码错误');
        }

        if ((int) $user['enabled'] !== 1) {
            throw new AppException('ACCOUNT_DISABLED', '账号已被禁用');
        }

        if (!Crypto::verifyPassword($password, (string) $user['password_hash'])) {
            $this->logs->write('warn', 'auth', 'Login failed', [
                'username' => $username,
                'ip' => IpHelper::maskIp($clientIp),
            ]);
            throw new AppException('INVALID_CREDENTIALS', '用户名或密码错误');
        }

        $token = Crypto::signJwt([
            'sub' => (string) $user['id'],
            'username' => (string) $user['username'],
            'role' => (string) $user['role'],
        ]);
        $csrfToken = Crypto::generateCsrfToken();

        $this->db->execute(
            'UPDATE admin_users SET last_login_at = ? WHERE id = ?',
            [gmdate('Y-m-d H:i:s'), (string) $user['id']]
        );

        $this->auditLogs->record((string) $user['id'], 'login', 'admin_user', (string) $user['id'], [
            'ip' => IpHelper::maskIp($clientIp),
        ]);
        $this->logs->write('info', 'auth', "Admin login: {$user['username']}");

        return [
            'token' => $token,
            'csrfToken' => $csrfToken,
            'user' => [
                'id' => (string) $user['id'],
                'username' => (string) $user['username'],
                'role' => (string) $user['role'],
            ],
        ];
    }

    /**
     * @return array{loggedOut: bool}
     */
    public function logout(string $adminUserId, string $username = ''): array
    {
        $this->auditLogs->record($adminUserId, 'logout', 'admin_user', $adminUserId);
        if ($username !== '') {
            $this->logs->write('info', 'auth', "Admin logout: {$username}");
        }
        return ['loggedOut' => true];
    }

    /**
     * @return array{id: string, username: string, role: string, lastLoginAt: ?string}
     */
    public function getMe(string $adminUserId): array
    {
        $user = $this->db->fetchOne(
            'SELECT id, username, role, enabled, last_login_at FROM admin_users WHERE id = ? LIMIT 1',
            [$adminUserId]
        );

        if ($user === null || (int) $user['enabled'] !== 1) {
            throw new AppException('UNAUTHORIZED', '用户不存在或已被禁用');
        }

        return [
            'id' => (string) $user['id'],
            'username' => (string) $user['username'],
            'role' => (string) $user['role'],
            'lastLoginAt' => $user['last_login_at'] !== null ? (string) $user['last_login_at'] : null,
        ];
    }

    /**
     * @return array{changed: bool}
     */
    public function changePassword(
        string $adminUserId,
        string $currentPassword,
        string $newPassword,
        string $confirmPassword
    ): array {
        $this->validateNewPassword($newPassword, $confirmPassword);

        $user = $this->db->fetchOne(
            'SELECT id, username, password_hash, enabled FROM admin_users WHERE id = ? LIMIT 1',
            [$adminUserId]
        );

        if ($user === null || (int) $user['enabled'] !== 1) {
            throw new AppException('UNAUTHORIZED', '用户不存在或已被禁用');
        }

        $existingHash = (string) $user['password_hash'];
        if (!Crypto::verifyPassword($currentPassword, $existingHash)) {
            throw new AppException('INVALID_CURRENT_PASSWORD', '当前密码错误');
        }

        if (Crypto::verifyPassword($newPassword, $existingHash)) {
            throw new AppException('PASSWORD_UNCHANGED', '新密码不能与当前密码相同');
        }

        $newHash = Crypto::hashPassword($newPassword);
        $this->db->execute(
            'UPDATE admin_users SET password_hash = ?, updated_at = ? WHERE id = ?',
            [$newHash, gmdate('Y-m-d H:i:s'), $adminUserId]
        );

        $this->auditLogs->record($adminUserId, 'change_password', 'admin_user', $adminUserId);
        $this->logs->write('info', 'auth', 'Admin password changed', [
            'adminUserId' => $adminUserId,
            'username' => (string) $user['username'],
        ]);

        return ['changed' => true];
    }

    private function validateNewPassword(string $newPassword, string $confirmPassword): void
    {
        if (strlen($newPassword) < 8 || strlen($newPassword) > 128) {
            throw new AppException('INVALID_PASSWORD_INPUT', '新密码长度必须在 8 到 128 位之间');
        }
        if (preg_match('/[A-Za-z]/', $newPassword) !== 1 || preg_match('/[0-9]/', $newPassword) !== 1) {
            throw new AppException('INVALID_PASSWORD_INPUT', '新密码必须同时包含字母和数字');
        }
        if ($newPassword !== $confirmPassword) {
            throw new AppException('INVALID_PASSWORD_INPUT', '两次输入的新密码不一致');
        }
    }
}
