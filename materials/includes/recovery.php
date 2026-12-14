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
const MAT_WELCOME_TTL    = 72 * 60; // minutes a new user's "set your password" link stays valid

/** Absolute URL of the Materials module, preferring the configured APP_URL */
function mat_public_url(): string
{
    $app = rtrim((string)getenv('APP_URL'), '/');
    return $app !== '' ? $app . '/materials' : MAT_URL;
}

/**
 * Send a plain-text email. Uses SMTP when SMTP_HOST is set in .env (recommended: hosts such as
 * Hostinger drop PHP mail() unless the sender is a real mailbox), otherwise PHP mail().
 * Returns '' on success or a short error description.
 */
function mat_send_mail(string $to, string $subject, string $text): string
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $to)) {
        return "invalid recipient address";
    }
    $smtpUser = (string)getenv('SMTP_USER');
    // With SMTP the sender must be the mailbox we log in as, or hosts like Hostinger reject the message
    $from     = (getenv('SMTP_HOST') && $smtpUser !== '') ? $smtpUser
              : (getenv('MAIL_FROM') ?: 'noreply@' . mat_mail_domain());
    $from     = preg_replace('/[\r\n<>"]/', '', $from);
    $name     = str_replace(["\r", "\n", '"'], '', APP_NAME . ' Materials');
    $subj     = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $body     = chunk_split(base64_encode($text), 76, "\r\n");

    $headers = [
        'Date: ' . date('r'),
        "From: \"{$name}\" <{$from}>",
        "Message-ID: <" . bin2hex(random_bytes(12)) . '@' . mat_mail_domain() . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];

    if (getenv('SMTP_HOST')) {
        $err = mat_smtp_send($from, $to, array_merge($headers, ["To: <{$to}>", "Subject: {$subj}"]), $body);
    } elseif (!function_exists('mail')) {
        $err = 'PHP mail() is disabled on this server; set SMTP_* in .env';
    } else {
        $err = @mail($to, $subj, $body, implode("\r\n", $headers)) ? '' : 'PHP mail() returned false';
    }
    if ($err !== '') error_log("Materials mail to {$to} failed: {$err}");
    return $err;
}

/** Domain used for Message-ID / fallback sender, from APP_URL or the request */
function mat_mail_domain(): string
{
    $host = parse_url((string)getenv('APP_URL'), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $host = preg_replace('/^www\./', '', strtolower(preg_replace('/[^A-Za-z0-9.-]/', '', $host)));
    return $host ?: 'localhost';
}

/**
 * Minimal SMTP client (AUTH LOGIN over SSL on 465, STARTTLS on 587, or plain for local testing).
 * .env: SMTP_HOST, SMTP_PORT (465), SMTP_SECURE (ssl|tls|none), SMTP_USER, SMTP_PASS
 */
function mat_smtp_send(string $from, string $to, array $headers, string $body): string
{
    $host   = (string)getenv('SMTP_HOST');
    $secure = strtolower((string)(getenv('SMTP_SECURE') ?: 'ssl'));
    $port   = (int)(getenv('SMTP_PORT') ?: ($secure === 'ssl' ? 465 : 587));
    $user   = (string)getenv('SMTP_USER');
    $pass   = (string)getenv('SMTP_PASS');

    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $fp = @stream_socket_client($remote, $errno, $errstr, 15);
    if (!$fp) return "cannot connect to {$host}:{$port} ({$errstr})";
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): array {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $data .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') break;
        }
        return [(int)substr($data, 0, 3), trim($data)];
    };
    $cmd = function (string $c, array $ok, ?string $label = null) use ($fp, $read): ?string {
        fwrite($fp, $c . "\r\n");
        [$code, $msg] = $read();
        if (in_array($code, $ok, true)) return null;
        return ($label ?? strtok($c, ' :')) . " rejected: {$msg}";
    };

    $err = null;
    try {
        [$code, $msg] = $read();
        if ($code !== 220) return "bad greeting: {$msg}";
        $ehlo = 'EHLO ' . mat_mail_domain();
        $err = $cmd($ehlo, [250]);
        if (!$err && $secure === 'tls') {
            $err = $cmd('STARTTLS', [220]);
            if (!$err && !stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) $err = 'STARTTLS handshake failed';
            if (!$err) $err = $cmd($ehlo, [250]);
        }
        if (!$err && $user !== '') {
            $err = $cmd('AUTH LOGIN', [334])
                ?? $cmd(base64_encode($user), [334], 'username')
                ?? $cmd(base64_encode($pass), [235], 'password');
            if ($err) $err = 'login failed (check SMTP_USER / SMTP_PASS): ' . $err;
        }
        $err = $err ?? $cmd("MAIL FROM:<{$from}>", [250])
                    ?? $cmd("RCPT TO:<{$to}>", [250, 251])
                    ?? $cmd('DATA', [354]);
        if (!$err) {
            $msg = implode("\r\n", $headers) . "\r\n\r\n" . $body;
            $msg = preg_replace('/^\./m', '..', $msg); // dot-stuffing
            $err = $cmd(rtrim($msg, "\r\n") . "\r\n.", [250], 'message');
        }
        fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
    return $err ?? '';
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

    if (!$users) {
        // Record why nothing was sent (visible in the Activity Log / mat_audit_log), without telling the visitor
        $chk = $pdo->prepare("SELECT id, is_active, email FROM mat_users WHERE username = :u");
        $chk->execute([':u' => $login]);
        if ($row = $chk->fetch()) {
            $why = !(int)$row['is_active'] ? 'account is disabled' : 'account has no email address';
            mat_audit($pdo, (int)$row['id'], 'recovery_skipped', "Recovery requested but not sent: {$why}");
        }
        return;
    }

    foreach ($users as $user) {
        // Don't let someone flood an inbox
        $recent = $pdo->prepare('SELECT COUNT(*) FROM mat_password_resets WHERE user_id = :id AND created_at > :t');
        $recent->execute([':id' => $user['id'], ':t' => date('Y-m-d H:i:s', time() - MAT_RESET_COOLDOWN * 60)]);
        if ((int)$recent->fetchColumn() > 0) {
            mat_audit($pdo, (int)$user['id'], 'recovery_skipped', 'Recovery requested again within ' . MAT_RESET_COOLDOWN . ' minutes; not resent');
            continue;
        }

        $token = mat_issue_reset_token($pdo, (int)$user['id'], MAT_RESET_TTL);
        $link  = mat_public_url() . '/reset.php?token=' . $token;
        $ttl   = MAT_RESET_TTL;
        $body = "Hello {$user['full_name']},\n\n"
              . "Someone asked to recover the SGIR Materials account linked to this email address.\n\n"
              . "Your username is: {$user['username']}\n"
              . "(You can also sign in with this email address instead of your username.)\n\n"
              . "If you've forgotten your password, use this link to choose a new one. It works once and expires in {$ttl} minutes:\n"
              . "{$link}\n\n"
              . "If you remember your password, sign in as usual at " . mat_public_url() . "/login.php and ignore this email.\n"
              . "If you didn't ask for this, you can ignore this email. Your password has not changed.\n";
        $err = mat_send_mail($user['email'], 'Your SGIR Materials username and password reset', $body);
        if ($err === '') {
            mat_audit($pdo, (int)$user['id'], 'recovery_request', 'Username reminder / reset link emailed via ' . (getenv('SMTP_HOST') ? 'SMTP' : 'PHP mail()'));
        } else {
            // Free the cooldown so the user can retry once mail is fixed
            $pdo->prepare('DELETE FROM mat_password_resets WHERE token_hash = :h')->execute([':h' => hash('sha256', $token)]);
            mat_audit($pdo, (int)$user['id'], 'recovery_mail_failed', 'Reset email NOT sent: ' . $err);
        }
    }
}

/** Create a one-time password link for a user, cancelling any older ones. Returns the raw token. */
function mat_issue_reset_token(PDO $pdo, int $userId, int $ttlMinutes): string
{
    $pdo->prepare('UPDATE mat_password_resets SET used_at = :t WHERE user_id = :id AND used_at IS NULL')
        ->execute([':t' => mat_now(), ':id' => $userId]);
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO mat_password_resets (user_id, token_hash, expires_at, ip, created_at)
                   VALUES (:id, :h, :x, :ip, :t)')
        ->execute([':id' => $userId, ':h' => hash('sha256', $token),
                   ':x' => date('Y-m-d H:i:s', time() + $ttlMinutes * 60),
                   ':ip' => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45), ':t' => mat_now()]);
    return $token;
}

/**
 * Email a newly added user their username, sign-in address and a link to set their own password.
 * Returns '' on success or the mail error.
 */
function mat_send_welcome(PDO $pdo, array $user, array $addedBy, bool $hasTempPassword): string
{
    $token = mat_issue_reset_token($pdo, (int)$user['id'], MAT_WELCOME_TTL);
    $link  = mat_public_url() . '/reset.php?token=' . $token . '&welcome=1';
    $days  = intdiv(MAT_WELCOME_TTL, 60 * 24);
    $role  = MAT_ROLES[$user['role']][0] ?? $user['role'];
    $body  = "Hello {$user['full_name']},\n\n"
           . "{$addedBy['full_name']} has given you access to " . APP_NAME . " Materials, the warehouse and inventory system.\n\n"
           . "Access level: {$role}\n"
           . "Username:     {$user['username']}\n"
           . "You can sign in with your username or with this email address.\n\n"
           . "Set your password here (the link works once and expires in {$days} days):\n{$link}\n\n"
           . ($hasTempPassword ? "Your administrator also set a temporary password, which they will give you separately. You can use either.\n\n" : '')
           . "Sign in at: " . mat_public_url() . "/login.php\n\n"
           . "If the link has expired, use \"Forgot username or password?\" on the sign-in page.\n";
    $err = mat_send_mail($user['email'], 'Your ' . APP_NAME . ' Materials account', $body);
    if ($err !== '') {
        $pdo->prepare('DELETE FROM mat_password_resets WHERE token_hash = :h')->execute([':h' => hash('sha256', $token)]);
        mat_audit($pdo, (int)$addedBy['id'], 'welcome_mail_failed', "Welcome email to {$user['username']} NOT sent: {$err}");
    } else {
        mat_audit($pdo, (int)$addedBy['id'], 'welcome_sent', "Welcome email sent to {$user['username']}");
    }
    return $err;
}

/** Is this email already used by another account? (case-insensitive) */
function mat_email_taken(PDO $pdo, string $email, int $exceptId = 0): bool
{
    if ($email === '') return false;
    $st = $pdo->prepare('SELECT COUNT(*) FROM mat_users WHERE LOWER(email) = LOWER(:e) AND id <> :id');
    $st->execute([':e' => $email, ':id' => $exceptId]);
    return (int)$st->fetchColumn() > 0;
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
