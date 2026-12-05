<?php

declare(strict_types=1);

namespace SharpPhp\Tests;

/**
 * HttpClient with await: requests in flight at the same time, statuses, errors and request bodies, against PHP's
 * built-in web server (which answers each request after 500 ms); and HttpClient as .NET 10's, whose output on the same
 * program and server is the expected one.
 */
final class HttpClientTest extends TestCase
{
    /** @var list<resource> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            // The workers of "php -S" outlive their master's SIGTERM: stop them first (Windows has
            // no workers).
            $status = proc_get_status($server);
            if ($status['running'] && PHP_OS_FAMILY !== 'Windows') {
                exec('pkill -TERM -P ' . (int) $status['pid']);
            }
            proc_terminate($server);
            proc_close($server);
        }
        $this->servers = [];
        parent::tearDown();
    }

    public function testRequestsRunAtTheSameTime(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('HttpClient needs ext-curl');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            // Starting and stopping the test servers (php -S) is not set up for Windows.
            self::markTestSkipped('The test servers are not set up for Windows');
        }
        $url = $this->startServer();
        // One server per parallel request: a single "php -S" may hand all three connections to one of its
        // workers, which then answers them one after another (seen on GitHub's runners), so the overlap
        // would depend on the server, not on HttpClient.
        [$a, $b, $c] = [$this->startServer(), $this->startServer(), $this->startServer()];

        $result = $this->runProject(['Program.sphp' => <<<CS
            using System;
            using System.Linq;

            var http = new HttpClient { BaseAddress = new Uri("$url") };
            await http.GetStringAsync("/warm-up");

            foreach (var server in new[] { "$a", "$b", "$c" }) await http.GetStringAsync(server + "/warm-up");

            // One after another would take at least 1500 ms; at the same time about 500 ms.
            var started = Environment.TickCount;
            var pages = await Task.WhenAll(new[] { "$a/a", "$b/b", "$c/c" }.Select(u => http.GetStringAsync(u)));
            var elapsed = Environment.TickCount - started;
            Console.WriteLine(string.Join(" | ", pages));
            Console.WriteLine(elapsed < 1200 ? "at the same time" : \$"one after another ({elapsed} ms)");

            var missing = await http.GetAsync("/missing");
            Console.WriteLine(\$"{missing.StatusCode} {missing.ReasonPhrase} {missing.IsSuccessStatusCode}");
            try
            {
                await http.GetStringAsync("/missing");
            }
            catch (HttpRequestException e)
            {
                Console.WriteLine(e.Message + " " + e.StatusCode);
            }

            var posted = await http.PostAsync("/save", new StringContent("{\\"x\\":1}", null, "application/json"));
            Console.WriteLine(await posted.Content.ReadAsStringAsync());
            Console.WriteLine(posted.Content.Headers.ContentType);
            CS]);

        $this->assertSame(<<<'TXT'
            page /a | page /b | page /c
            at the same time
            NotFound Not Found False
            Response status code does not indicate success: 404 (Not Found). NotFound
            {"got":"{\"x\":1}","type":"application/json; charset=utf-8"}
            application/json

            TXT, $result['stdout'], $result['stderr']);
    }

    public function testBehavesAsDotNet(): void
    {
        if (!function_exists('curl_init')) {
            self::markTestSkipped('HttpClient needs ext-curl');
        }
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The test servers are not set up for Windows');
        }
        $url = $this->startServer(<<<'PHP'
            <?php
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if ($path === '/text') { header('Content-Type: text/plain'); echo 'hello'; return; }
            if (preg_match('~^/status/(\d+)$~', $path, $m)) { http_response_code((int) $m[1]); echo "s$m[1]"; return; }
            if ($path === '/slow') { sleep(2); echo 'slow'; return; }
            if ($path === '/headers') { header('X-A: 1'); header('X-A: 2', false); header('X-B: b'); header('Content-Language: hy'); echo 'h'; return; }
            if ($path === '/redirect') { header('Location: /text', true, 302); return; }
            if ($path === '/created') { header('Location: /items/5', true, 201); echo 'c'; return; }
            if ($path === '/latin1') { header('Content-Type: text/plain; charset=iso-8859-1'); echo "caf\xE9"; return; }
            if ($path === '/bom') { header('Content-Type: text/plain'); echo "\xEF\xBB\xBFbom"; return; }
            if ($path === '/echo') {
                $headers = [];
                foreach (getallheaders() as $name => $value) {
                    if (!in_array(strtolower($name), ['host', 'traceparent', 'connection'], true)) { $headers[strtolower($name)] = $value; }
                }
                ksort($headers);
                header('Content-Type: application/json');
                echo json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'uri' => $_SERVER['REQUEST_URI'], 'headers' => $headers, 'body' => file_get_contents('php://input')], JSON_UNESCAPED_SLASHES);
                return;
            }
            http_response_code(404); echo 'nope';
            PHP);
        // The program's output is .NET 10's on the same server ("refused": as Linux and macOS write it).
        $program = <<<'CS'
            using System.Net;
            using System.Net.Http.Headers;
            using System.Net.Sockets;
            using System.Text;

            const string U = "URL";
            async Task Try(string label, Func<Task> f) { try { await f(); } catch (Exception e) { Console.WriteLine($"{label}: {e.GetType().Name}: {e.Message}" + (e.InnerException is null ? "" : $" [{e.InnerException.GetType().Name}: {e.InnerException.Message}]")); } }
            void T(string label, Action f) { try { f(); } catch (Exception e) { Console.WriteLine($"{label}: {e.GetType().Name}: {e.Message}"); } }
            string Nl(object? o) => (o?.ToString() ?? "<null>").Replace(U, "").Replace("\r", "").Replace("\n", "|");

            var http = new HttpClient { BaseAddress = new Uri(U) };
            Console.WriteLine(http.Timeout);
            T("timeout-zero", () => http.Timeout = TimeSpan.Zero);
            var r404 = await http.GetAsync("/status/404");
            Console.WriteLine($"{r404.StatusCode} {(int)r404.StatusCode} {r404.ReasonPhrase} {r404.IsSuccessStatusCode} {await r404.Content.ReadAsStringAsync()}");
            var r418 = await http.GetAsync("/status/418");
            Console.WriteLine($"{r418.StatusCode} {(int)r418.StatusCode} {r418.StatusCode == HttpStatusCode.OK}");
            T("after-start", () => http.Timeout = TimeSpan.FromSeconds(5));
            var rh = await http.GetAsync("/headers");
            Console.WriteLine(string.Join("|", rh.Headers.GetValues("X-A")) + " " + rh.Headers.TryGetValues("X-Missing", out _) + " " + rh.Content.Headers.ContentType!.MediaType + " " + rh.Content.Headers.ContentType.CharSet + " " + rh.Content.Headers.ContentLength + " " + string.Join(",", rh.Content.Headers.ContentLanguage));
            T("misused", () => rh.Headers.Contains("Content-Type"));
            T("missing", () => rh.Headers.GetValues("X-Missing"));
            foreach (var h in rh.Headers.Where(h => h.Key.StartsWith("X-") && h.Key != "X-Powered-By")) Console.WriteLine($"{h.Key}: {string.Join(",", h.Value)}");
            var created = await http.PostAsync("/created", null);
            Console.WriteLine($"{created.StatusCode} {created.Headers.Location}");
            var redirected = await http.GetAsync("/redirect");
            Console.WriteLine($"{redirected.StatusCode} {await redirected.Content.ReadAsStringAsync()} {redirected.RequestMessage!.RequestUri!.AbsolutePath}");

            var echo = new HttpClient { BaseAddress = new Uri(U) };
            echo.DefaultRequestHeaders.Authorization = new AuthenticationHeaderValue("Bearer", "tok");
            echo.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("application/json"));
            echo.DefaultRequestHeaders.Accept.Add(new MediaTypeWithQualityHeaderValue("text/plain", 0.5));
            echo.DefaultRequestHeaders.UserAgent.Add(new ProductInfoHeaderValue("Test", "1.0"));
            echo.DefaultRequestHeaders.Add("X-Multi", new[] { "a", "b" });
            Console.WriteLine(Nl(echo.DefaultRequestHeaders));
            T("misused-request", () => echo.DefaultRequestHeaders.Add("Content-Type", "text/plain"));
            T("bad-name", () => echo.DefaultRequestHeaders.Add("Bad Name", "x"));
            T("single", () => echo.DefaultRequestHeaders.Add("Authorization", "Basic x"));
            T("bad-accept", () => echo.DefaultRequestHeaders.Accept.ParseAdd("bad"));
            Console.WriteLine(await echo.GetStringAsync("/echo"));
            Console.WriteLine(await (await echo.PostAsync("/echo", new StringContent("{\"x\":1}", Encoding.UTF8, "application/json"))).Content.ReadAsStringAsync());
            Console.WriteLine(await (await echo.PutAsync("/echo", new FormUrlEncodedContent(new Dictionary<string, string> { ["a"] = "1 2", ["b"] = "&=ü" }))).Content.ReadAsStringAsync());
            var request = new HttpRequestMessage(HttpMethod.Patch, "/echo?q=1") { Content = new ByteArrayContent(new byte[] { 65, 66 }) };
            request.Headers.Add("X-R", "r");
            Console.WriteLine(Nl(request));
            var sent = await echo.SendAsync(request);
            Console.WriteLine(await sent.Content.ReadAsStringAsync());
            Console.WriteLine(Nl(request.RequestUri) + " " + (sent.RequestMessage == request));
            await Try("sent-twice", async () => await echo.SendAsync(request));
            var head = await echo.SendAsync(new HttpRequestMessage(HttpMethod.Head, "/text"));
            Console.WriteLine($"{head.StatusCode} [{await head.Content.ReadAsStringAsync()}] {head.Content.Headers.ContentType}");
            Console.WriteLine(await echo.GetStringAsync("/latin1") + " " + await echo.GetStringAsync("/bom") + " " + (await echo.GetByteArrayAsync("/text")).Length);

            await Try("refused", async () => await new HttpClient().GetStringAsync("http://127.0.0.1:1/"));
            try { await new HttpClient().GetAsync("http://127.0.0.1:1/"); } catch (HttpRequestException e) when (e.InnerException is SocketException s) { Console.WriteLine($"{e.HttpRequestError} {s.SocketErrorCode} {e.StatusCode is null}"); }
            await Try("relative", async () => await new HttpClient().GetAsync("/x"));
            var disposed = new HttpClient();
            disposed.Dispose();
            await Try("disposed", async () => await disposed.GetStringAsync(U + "/text"));
            var slow = new HttpClient { Timeout = TimeSpan.FromSeconds(1) };
            await Try("timeout", async () => await slow.GetStringAsync(U + "/slow"));
            var cts = new CancellationTokenSource(300);
            await Try("canceled", async () => await echo.GetStringAsync("/slow", cts.Token));
            CS;

        $result = $this->runProject(['Program.sphp' => str_replace('"URL"', '"' . $url . '"', $program)]);

        $this->assertSame(<<<'TXT'
            00:01:40
            timeout-zero: ArgumentOutOfRangeException: value ('00:00:00') must be greater than '00:00:00'. (Parameter 'value')
            Actual value was 00:00:00.
            NotFound 404 Not Found False s404
            418 418 False
            after-start: InvalidOperationException: This instance has already started one or more requests. Properties can only be modified before sending the first request.
            1|2 False text/html UTF-8 1 hy
            misused: InvalidOperationException: Misused header name, 'Content-Type'. Make sure request headers are used with HttpRequestMessage, response headers with HttpResponseMessage, and content headers with HttpContent objects.
            missing: InvalidOperationException: The given header was not found.
            X-A: 1,2
            X-B: b
            Created /items/5
            OK hello /text
            Authorization: Bearer tok|Accept: application/json, text/plain; q=0.5|User-Agent: Test/1.0|X-Multi: a, b|
            misused-request: InvalidOperationException: Misused header name, 'Content-Type'. Make sure request headers are used with HttpRequestMessage, response headers with HttpResponseMessage, and content headers with HttpContent objects.
            bad-name: FormatException: The header name 'Bad Name' has an invalid format.
            single: FormatException: Cannot add value because header 'Authorization' does not support multiple values.
            bad-accept: FormatException: The format of value 'bad' is invalid.
            {"method":"GET","uri":"/echo","headers":{"accept":"application/json, text/plain; q=0.5","authorization":"Bearer tok","user-agent":"Test/1.0","x-multi":"a, b"},"body":""}
            {"method":"POST","uri":"/echo","headers":{"accept":"application/json, text/plain; q=0.5","authorization":"Bearer tok","content-length":"7","content-type":"application/json; charset=utf-8","user-agent":"Test/1.0","x-multi":"a, b"},"body":"{\"x\":1}"}
            {"method":"PUT","uri":"/echo","headers":{"accept":"application/json, text/plain; q=0.5","authorization":"Bearer tok","content-length":"20","content-type":"application/x-www-form-urlencoded","user-agent":"Test/1.0","x-multi":"a, b"},"body":"a=1+2&b=%26%3D%C3%BC"}
            Method: PATCH, RequestUri: '/echo?q=1', Version: 1.1, Content: System.Net.Http.ByteArrayContent, Headers:|{|  X-R: r|}
            {"method":"PATCH","uri":"/echo?q=1","headers":{"accept":"application/json, text/plain; q=0.5","authorization":"Bearer tok","content-length":"2","user-agent":"Test/1.0","x-multi":"a, b","x-r":"r"},"body":"AB"}
            /echo?q=1 True
            sent-twice: InvalidOperationException: The request message was already sent. Cannot send the same request message multiple times.
            OK [] text/plain; charset=UTF-8
            café bom 5
            refused: HttpRequestException: Connection refused (127.0.0.1:1) [SocketException: Connection refused]
            ConnectionError ConnectionRefused True
            relative: InvalidOperationException: An invalid request URI was provided. Either the request URI must be an absolute URI or BaseAddress must be set.
            disposed: ObjectDisposedException: Cannot access a disposed object.
            Object name: 'System.Net.Http.HttpClient'.
            timeout: TaskCanceledException: The request was canceled due to the configured HttpClient.Timeout of 1 seconds elapsing. [TimeoutException: The operation was canceled.]
            canceled: TaskCanceledException: The operation was canceled. [TaskCanceledException: The operation was canceled.]

            TXT, $result['stdout'], $result['stderr']);
    }

    private function startServer(?string $router = null): string
    {
        $root = $this->tempDir();
        file_put_contents("$root/router.php", $router ?? <<<'PHP'
            <?php
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if ($path !== '/warm-up') { usleep(500000); }
            if ($path === '/missing') { http_response_code(404); echo 'nope'; return; }
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                header('Content-Type: application/json');
                echo json_encode(['got' => file_get_contents('php://input'), 'type' => $_SERVER['CONTENT_TYPE'] ?? ''], JSON_UNESCAPED_SLASHES);
                return;
            }
            echo "page $path";
            PHP);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        $env = getenv();
        $env['PHP_CLI_SERVER_WORKERS'] = '8'; // answer requests in parallel
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/router.php"], [1 => ['file', self::nullDevice(), 'w'], 2 => ['file', self::nullDevice(), 'w']], $pipes, $root, $env);
        self::assertIsResource($server);
        $this->servers[] = $server;
        for ($i = 0; $i < 100; $i++) {
            $connection = @fsockopen('127.0.0.1', $port);
            if ($connection !== false) {
                fclose($connection);

                return "http://127.0.0.1:$port";
            }
            usleep(50_000);
        }
        self::fail('The test server did not start');
    }
}
