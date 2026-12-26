<?php

/**
 * SSE Stream Tests
 *
 * Covers issue #50: import page stuck on "Connecting..." when the web server
 * buffers the response (mod_fcgid) or answers the SSE request with an HTTP error.
 *
 * @package BigDump\Tests
 */

declare(strict_types=1);

namespace BigDump\Tests;

require_once __DIR__ . '/TestRunner.php';

spl_autoload_register(function (string $class): void {
    if (str_starts_with($class, 'BigDump\\')) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, 8)) . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
    }
});

use BigDump\Config\Config;
use BigDump\Models\ImportSession;
use BigDump\Services\AjaxService;
use BigDump\Services\ImportService;
use BigDump\Services\SseService;
use ReflectionClass;

$runner = new TestRunner();

echo "SSE Stream Test Suite\n\n";

/**
 * Capture what a callable prints, even though SseService flushes its buffers.
 */
function captureOutput(callable $fn): string
{
    $output = '';
    ob_start(function (string $chunk) use (&$output): string {
        $output .= $chunk;
        return '';
    });
    $fn();
    ob_end_flush();
    return $output;
}

$runner->test('mod_fcgid: each event overflows the 64KB server buffer', function () use ($runner) {
    $sse = new SseService('cgi-fcgi');
    $output = captureOutput(fn() => $sse->sendEvent('progress', ['a' => 1]));
    $runner->assertTrue(str_starts_with($output, "event: progress\ndata: {\"a\":1}\n\n"));
    $runner->assertTrue(strlen($output) > 65536, 'Event does not fill the buffer');
});

$runner->test('mod_fcgid: keepalive overflows the 64KB server buffer', function () use ($runner) {
    $sse = new SseService('cgi-fcgi');
    $output = captureOutput(fn() => $sse->sendKeepAlive());
    $runner->assertTrue(strlen($output) > 65536, 'Keepalive does not fill the buffer');
});

$runner->test('other SAPIs: events are not padded', function () use ($runner) {
    $sse = new SseService('apache2handler');
    $output = captureOutput(fn() => $sse->sendEvent('progress', ['a' => 1]));
    $runner->assertEquals("event: progress\ndata: {\"a\":1}\n\n", $output);
});

$runner->test('heartbeat fires while a batch is being processed', function () use ($runner) {
    $uploadDir = sys_get_temp_dir() . '/bigdump_sse_' . getmypid();
    mkdir($uploadDir);
    $dump = $uploadDir . '/dump.sql';
    file_put_contents($dump, str_repeat("-- comment\n", 50));
    $configFile = $uploadDir . '/config.php';
    file_put_contents($configFile, '<?php return ' . var_export(['upload_dir' => $uploadDir], true) . ';');

    try {
        $service = new ImportService(new Config($configFile));
        $beats = 0;
        $service->setHeartbeat(function () use (&$beats): void {
            $beats++;
        }, 0.0);

        $service->getFileHandler()->open('dump.sql');
        $session = ImportSession::fromRequest('dump.sql', 1, 0, 0, ';', '', false, '');
        $method = (new ReflectionClass($service))->getMethod('processLines');
        $method->invoke($service, $session);
        $service->getFileHandler()->close();

        $runner->assertTrue($beats >= 50, "Expected at least 50 heartbeats, got {$beats}");
    } finally {
        unlink($dump);
        unlink($configFile);
        rmdir($uploadDir);
    }
});

$runner->test('generated script has no duplicate parameters (SyntaxError in strict mode)', function () use ($runner) {
    $session = ImportSession::fromRequest('dump.sql', 1, 0, 0, ';', '', false, '');
    $script = (new AjaxService(new Config(dirname(__DIR__) . '/config/config.example.php')))
        ->createAjaxScript($session, ['home' => '/', 'sse_import' => '/import/sse']);
    preg_match_all('/function\s*(\w*)\s*\(([^)]*)\)/', $script, $functions, PREG_SET_ORDER);
    $runner->assertTrue(count($functions) > 0, 'No function found in the script');
    foreach ($functions as [, $name, $params]) {
        $names = array_filter(array_map('trim', explode(',', $params)));
        $runner->assertEquals(count($names), count(array_unique($names)), "Duplicate parameter in {$name}()");
    }
});

$runner->test('generated script is valid JavaScript (requires node)', function () use ($runner) {
    exec('node --version 2>&1', $ignored, $missing);
    if ($missing !== 0) {
        echo "  SKIP: node is not available\n";
        return;
    }
    $session = ImportSession::fromRequest('dump.sql', 1, 0, 0, ';', '', false, '');
    $script = (new AjaxService(new Config(dirname(__DIR__) . '/config/config.example.php')))
        ->createAjaxScript($session, ['home' => '/', 'sse_import' => '/import/sse']);
    $file = sys_get_temp_dir() . '/bigdump_sse_' . getmypid() . '.js';
    file_put_contents($file, preg_replace('~</?script[^>]*>~', '', $script));
    exec('node --check ' . escapeshellarg($file) . ' 2>&1', $output, $status);
    unlink($file);
    $runner->assertEquals(0, $status, implode("\n", $output));
});

$runner->test('client reports a refused SSE request on first failure', function () use ($runner) {
    $source = file_get_contents((new ReflectionClass(AjaxService::class))->getFileName());
    $start = strpos($source, 'source.onerror = function(e) {');
    $handler = substr($source, $start, strpos($source, 'Wait for DOM before starting') - $start);
    $runner->assertTrue(str_contains($handler, 'displayErrorInPage('), 'No visible error');
    $runner->assertFalse(str_contains($handler, 'maxReconnectAttempts'), 'Still waits for retries that never happen');
});

echo "\n";
exit($runner->summary());
