<?php
declare(strict_types=1);

use KramKit\Smtp\Model\Config\Profile;
use KramKit\Smtp\Model\Oauth\Tokens;
use KramKit\Smtp\Model\Smtp\Relay;
use KramKit\Smtp\Model\Smtp\Session;
use Symfony\Component\Mime\Email;

if (PHP_SAPI !== 'cli') {
    exit;
}

if ($argc !== 3 || !is_file($argv[1] . '/vendor/autoload.php')) {
    fwrite(STDERR, "Usage: run-relay.sh MAGENTO_ROOT\n");
    exit(2);
}

require $argv[1] . '/vendor/autoload.php';
$module = dirname(__DIR__, 2);
spl_autoload_register(static function (string $class) use ($module): void {
    $prefix = 'KramKit\\Smtp\\';
    if (str_starts_with($class, $prefix)) {
        $file = $module . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

function message(): Email
{
    $message = (new Email())
        ->from('sender@example.test')
        ->to('to@example.test')
        ->cc('cc@example.test')
        ->bcc('bcc@example.test')
        ->subject('Synthetic delivery')
        ->text('Synthetic body')
        ->html('<p>Synthetic body</p>')
        ->attach("%PDF-1.4\n% synthetic\n%%EOF", 'receipt.pdf', 'application/pdf')
        ->attach('Synthetic attachment', 'sample.txt', 'text/plain');
    $message->getHeaders()->addTextHeader('X-Test-Reference', 'fixture-123');
    return $message;
}

/** Run one local SMTP session and retrieve its sanitized report. */
function exercise(string $mode, string $security, string $auth, string $temporary, bool $probe = false, bool $untrusted = false): array
{
    $fixture = dirname(__DIR__) . '/Fixture/relay.py';
    $report = $temporary . '/report.json';
    if (is_file($report)) {
        unlink($report);
    }
    $certificate = $temporary . ($untrusted ? '/untrusted' : '/server');
    $process = proc_open([
        'python3', $fixture, '--cert', $certificate . '.crt', '--key', $certificate . '.key',
        '--mode', $mode, '--report', $report,
    ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Cannot start loopback fixture');
    try {
        fclose($pipes[0]);
        $port = (int) trim((string) fgets($pipes[1]));
        check($port > 0, 'Fixture did not announce a port');
        if ($mode === 'xoauth') {
            $host = $auth === 'google' ? 'smtp.gmail.com' : 'smtp.office365.com';
            $profile = new Profile($host, 587, 'starttls', $auth, 'relay-user', '', 3, 'fixture');
            $session = new Session($profile, 'synthetic-access');
            // Override the socket before opening it. OAuth profiles keep fixed production endpoints.
            $session->getStream()->setHost('127.0.0.1')->setPort($port);
            $session->start();
            $session->send(message());
            $session->stop();
            $result = null;
        } else {
            $profile = new Profile('127.0.0.1', $port, $security, $auth, 'relay-user', 'relay-password', 3);
            $relay = new Relay((new ReflectionClass(Tokens::class))->newInstanceWithoutConstructor());
            $result = $relay->run($profile, $probe ? null : message());
        }
        fclose($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $process = null;
        check($exit === 0 && $errors === '', 'Fixture exited with an error');
        check(is_file($report), 'Fixture report missing');
        $record = json_decode(file_get_contents($report), true, 512, JSON_THROW_ON_ERROR);
        $fields = $result?->fields() ?? [];
        $serialized = json_encode($fields, JSON_THROW_ON_ERROR);
        foreach (['relay-user', 'relay-password', 'private@example.test', 'sender@example.test'] as $secret) {
            check(!str_contains($serialized, $secret), 'Result disclosed sensitive data');
        }
        return [$fields, $record];
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }
}

try {
    foreach ([
        ['starttls', 'starttls', 'plain'], ['starttls', 'starttls', 'login'],
        ['implicit', 'implicit', 'plain'], ['implicit', 'implicit', 'login'],
    ] as [$mode, $security, $auth]) {
        [$result, $record] = exercise($mode, $security, $auth, $argv[2]);
        check($result['status'] === 'accepted' && $result['smtp_code'] === 250, "$mode acceptance");
        check($record['tls'] && $record['authenticated'], "$mode TLS and authentication");
        check($record['mail_from'] === 'sender@example.test', "$mode sender");
        check($record['recipients'] === ['to@example.test', 'cc@example.test', 'bcc@example.test'], "$mode recipients");
        check(str_contains($record['data'], 'X-Test-Reference: fixture-123'), "$mode custom header");
        check(str_contains($record['data'], 'sample.txt') && str_contains($record['data'], base64_encode('Synthetic attachment')), "$mode attachment");
        check(str_contains($record['data'], 'receipt.pdf') && str_contains($record['data'], 'application/pdf'), "$mode PDF");
        check(str_contains($record['data'], 'multipart/alternative'), "$mode alternative parts");
        check(!preg_match('/^Bcc:/mi', $record['data']), "$mode Bcc confidentiality");
        check(in_array('AUTH', $record['commands'], true), "$mode authentication command");
        echo "PASS $mode $auth delivery\n";
    }

    foreach (['google', 'microsoft'] as $provider) {
        [, $record] = exercise('xoauth', 'starttls', $provider, $argv[2]);
        check($record['authenticated'] && $record['tls'] && $record['data'] !== '', 'XOAUTH2 submission');
        check(!str_contains($record['data'], 'synthetic-access'), 'Bearer leaked into message');
        echo "PASS $provider XOAUTH2 loopback\n";
    }
    foreach (['temporary-hello' => 421, 'temporary-auth' => 454] as $mode => $code) {
        [$result, $record] = exercise($mode, 'starttls', 'plain', $argv[2]);
        check($result['status'] === 'temporary_failure' && $result['smtp_code'] === $code, "$mode classification");
        check(!in_array('MAIL', $record['commands'], true), "$mode attempted mail");
        echo "PASS $mode classification\n";
    }
    [$result, $record] = exercise('probe', 'starttls', 'plain', $argv[2], true);
    check($result['status'] === 'authenticated' && $record['authenticated'], 'Probe authentication');
    check(!array_intersect(['MAIL', 'RCPT', 'DATA'], $record['commands']) && $record['data'] === '', 'Probe sent mail');
    echo "PASS authentication-only probe\n";

    foreach ([
        ['downgrade', 'starttls', false, 'negotiation_failed'],
        ['starttls', 'starttls', true, 'negotiation_failed'],
        ['implicit', 'implicit', true, 'connection_failed'],
        ['no-auth', 'starttls', false, 'authentication_failed'],
        ['bad-auth', 'starttls', false, 'authentication_failed'],
    ] as [$mode, $security, $untrusted, $expected]) {
        [$result, $record] = exercise($mode, $security, 'plain', $argv[2], false, $untrusted);
        check($result['status'] === $expected, "$mode failure classification: " . json_encode($result));
        check(!in_array('MAIL', $record['commands'], true), "$mode attempted mail");
        if ($mode !== 'bad-auth') {
            check(!in_array('AUTH', $record['commands'], true), "$mode disclosed credentials");
        }
        echo "PASS $mode" . ($untrusted ? ' untrusted certificate' : '') . " fails closed\n";
    }

    foreach ([
        ['temporary', 'temporary_failure', 451],
        ['permanent', 'rejected', 550],
        ['uncertain', 'uncertain', null],
    ] as [$mode, $expected, $code]) {
        [$result, $record] = exercise($mode, 'starttls', 'plain', $argv[2]);
        check($result['status'] === $expected && $result['smtp_code'] === $code, "$mode classification: " . json_encode($result));
        check($result['stage'] === ($mode === 'uncertain' ? 'confirmation' : 'recipient'), "$mode stage");
        check($mode !== 'uncertain' || $record['data'] !== '', 'Uncertain result must follow DATA');
        echo "PASS $mode classification\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, "FAIL " . $error->getMessage() . "\n");
    exit(1);
}
