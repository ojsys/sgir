<?php
/**
 * Account recovery: emailed username reminders and one-time password reset links.
 *
 * - Only a SHA-256 hash of each token is stored, so a database leak can't be used to reset passwords.
 * - Links expire after MAT_RESET_TTL minutes and work once; a new request or a successful reset
 *   cancels every older link for that account.
 * - Set APP_URL in .env (e.g. https://www.example.com) so links never trust the request's Host header.
 */

const MAT_RESET_TTL      = 60; // minutes a reset link stays valid
const MAT_RESET_COOLDOWN = 2;  // minutes between emails to the same account

/** Absolute URL of the Materials module, preferring the configured APP_URL */
function mat_public_url(): string
{
    $app = rtrim((string)getenv('APP_URL'), '/');
    return $app !== '' ? $app . '/materials' : MAT_URL;
}

function mat_send_mail(string $to, string $subject, string $text): bool
{
    $from    = getenv('MAIL_FROM') ?: 'noreply@sgir.com';
    $name    = str_replace(["\r", "\n", '"'], '', APP_NAME . ' Materials');
    $headers = "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "From: \"{$name}\" <{$from}>\r\n"
             . "X-Mailer: PHP/" . phpversion() . "\r\n";
    $ok = @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $text, $headers, '-f' . $from);
    if (!$ok) error_log("Materials mail failed to: {$to}");
    return $ok;
}

/**
 * Handle a "forgot username or password" request.
 * Looks up active accounts by username or email and emails each one its username and a reset link.
 * Returns nothing on purpose: callers must show the same message whether or not anything matched.
 */
function mat_request_recovery(PDO $pdo, string $login): void
{
    $login = trim($login);
    if ($login === '' || strlen($login) > 150) return;

    $st = $pdo->prepare("SELECT id, username, full_name, email FROM mat_users
                         WHERE is_active = 1 AND email <> '' AND (username = :u OR LOWER(email) = LOWER(:e))");
    $st->execute([':u' => $login, ':e' => $login]);
    $users = $st->fetchAll();

    foreach ($users as $user) {
        // Don't let someone flood an inbox
        $recent = $pdo->prepare('SELECT COUNT(*) FROM mat_password_resets WHERE user_id = :id AND created_at > :t');
        $recent->execute([':id' => $user['id'], ':t' => date('Y-m-d H:i:s', time() - MAT_RESET_COOLDOWN * 60)]);
        if ((int)$recent->fetchColumn() > 0) continue;

        // Only the newest link works
        $pdo->prepare('UPDATE mat_password_resets SET used_at = :t WHERE user_id = :id AND used_at IS NULL')
            ->execute([':t' => mat_now(), ':id' => $user['id']]);

        $token = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO mat_password_resets (user_id, token_hash, expires_at, ip, created_at)
                       VALUES (:id, :h, :x, :ip, :t)')
            ->execute([':id' => $user['id'], ':h' => hash('sha256', $token),
                       ':x' => date('Y-m-d H:i:s', time() + MAT_RESET_TTL * 60),
                       ':ip' => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45), ':t' => mat_now()]);

        $link = mat_public_url() . '/reset.php?token=' . $token;
        $ttl  = MAT_RESET_TTL;
        $body = "Hello {$user['full_name']},\n\n"
              . "Someone asked to recover the SGIR Materials account linked to this email address.\n\n"
              . "Your username is: {$user['username']}\n\n"
              . "If you've forgotten your password, use this link to choose a new one. It works once and expires in {$ttl} minutes:\n"
              . "{$link}\n\n"
              . "If you remember your password, sign in as usual at " . mat_public_url() . "/login.php and ignore this email.\n"
              . "If you didn't ask for this, you can ignore this email. Your password has not changed.\n";
        mat_send_mail($user['email'], 'Your SGIR Materials username and password reset', $body);
        mat_audit($pdo, (int)$user['id'], 'recovery_request', 'Username reminder / reset link emailed');
    }
}

/** Return the reset row joined with its user if the token is valid, unused, unexpired and the account is active */
function mat_find_reset(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = $pdo->prepare('SELECT r.id AS reset_id, r.expires_at, u.id, u.username, u.full_name
                         FROM mat_password_resets r JOIN mat_users u ON u.id = r.user_id
                         WHERE r.token_hash = :h AND r.used_at IS NULL AND u.is_active = 1');
    $st->execute([':h' => hash('sha256', $token)]);
    $row = $st->fetch();
    if (!$row || strtotime($row['expires_at']) < time()) return null;
    return $row;
}

/** Set the new password and cancel every outstanding link for that account */
function mat_complete_reset(PDO $pdo, array $reset, string $password): void
{
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE mat_users SET password_hash = :h WHERE id = :id')
        ->execute([':h' => password_hash($password, PASSWORD_DEFAULT), ':id' => $reset['id']]);
    $pdo->prepare('UPDATE mat_password_resets SET used_at = :t WHERE user_id = :id AND used_at IS NULL')
        ->execute([':t' => mat_now(), ':id' => $reset['id']]);
    $pdo->commit();
    mat_audit($pdo, (int)$reset['id'], 'password_reset', 'Password reset via emailed link');
}
