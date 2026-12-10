<?php
declare(strict_types=1);

// php bin/create-user.php --username dean --name "Dean" --admin
// Prompts for the password and stores only an argon2id hash.

if (PHP_SAPI !== 'cli') exit("CLI only\n");
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/auth.php';

$opts = getopt('', ['username:', 'name:', 'admin']);
$username = strtolower(trim((string) ($opts['username'] ?? '')));
if (!preg_match('/^[a-z0-9_.-]{2,64}$/', $username)) {
    fwrite(STDERR, "Usage: php bin/create-user.php --username <name> [--name \"Display Name\"] [--admin]\n");
    exit(1);
}
$displayName = str_cut((string) ($opts['name'] ?? $username), 100);
$isAdmin = array_key_exists('admin', $opts);

function prompt_hidden(string $label): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        // PowerShell reads the input without echoing it.
        $cmd = 'powershell -NoProfile -Command "$p = Read-Host -AsSecureString -Prompt \'' . $label . '\'; '
             . '[Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($p))"';
        $value = shell_exec($cmd);
        return rtrim((string) $value, "\r\n");
    }
    echo "$label: ";
    shell_exec('stty -echo');
    $value = fgets(STDIN);
    shell_exec('stty echo');
    echo "\n";
    return rtrim((string) $value, "\r\n");
}

if (q_one('SELECT id FROM users WHERE username = ?', [$username])) {
    fwrite(STDERR, "User \"$username\" already exists.\n");
    exit(1);
}

$password = prompt_hidden("Password for $username");
if (strlen($password) < 10) {
    fwrite(STDERR, "Use at least 10 characters.\n");
    exit(1);
}
if (prompt_hidden('Repeat password') !== $password) {
    fwrite(STDERR, "Passwords do not match.\n");
    exit(1);
}

q('INSERT INTO users (username, display_name, password_hash, is_admin) VALUES (?, ?, ?, ?)',
  [$username, $displayName, hash_password($password), $isAdmin ? 1 : 0]);
echo "Created user \"$username\" (id " . db()->lastInsertId() . ($isAdmin ? ', admin' : '') . ").\n";
