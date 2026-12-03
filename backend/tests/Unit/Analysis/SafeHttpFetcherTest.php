<?php

namespace Tests\Unit\Analysis;

use App\Enums\AnalysisErrorCode;
use App\Exceptions\Analysis\AnalysisException;
use App\Services\Analysis\SafeHttpFetcher;
use App\Services\Analysis\SafeUrlValidator;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SafeHttpFetcherTest extends TestCase
{
    private SafeHttpFetcher $fetcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fetcher = new SafeHttpFetcher(new SafeUrlValidator);
    }

    public function test_it_fetches_a_successful_response(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('<html>ok</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $result = $this->fetcher->fetch('https://example.com/');

        $this->assertSame(200, $result->httpStatus);
        $this->assertSame('<html>ok</html>', $result->body);
        $this->assertSame('https://example.com/', $result->finalUrl);
    }

    public function test_it_follows_and_revalidates_redirects(): void
    {
        Http::fake([
            'https://example.com/old' => Http::response('', 301, ['Location' => 'https://example.com/new']),
            'https://example.com/new' => Http::response('<html>moved</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        $result = $this->fetcher->fetch('https://example.com/old');

        $this->assertSame('https://example.com/new', $result->finalUrl);
        $this->assertSame('<html>moved</html>', $result->body);
    }

    public function test_it_rejects_a_redirect_to_an_unsafe_host(): void
    {
        Http::fake([
            'https://example.com/evil' => Http::response('', 302, ['Location' => 'http://backend:8000/']),
        ]);

        try {
            $this->fetcher->fetch('https://example.com/evil');
            $this->fail('Expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame(AnalysisErrorCode::UnsafeUrl, $e->errorCode);
        }
    }

    public function test_it_gives_up_after_max_redirects(): void
    {
        Http::fake([
            'https://example.com/a' => Http::response('', 301, ['Location' => 'https://example.com/b']),
            'https://example.com/b' => Http::response('', 301, ['Location' => 'https://example.com/c']),
            'https://example.com/c' => Http::response('', 301, ['Location' => 'https://example.com/d']),
            'https://example.com/d' => Http::response('', 301, ['Location' => 'https://example.com/e']),
        ]);

        $this->expectException(AnalysisException::class);

        try {
            $this->fetcher->fetch('https://example.com/a');
        } catch (AnalysisException $e) {
            $this->assertSame(AnalysisErrorCode::TooManyRedirects, $e->errorCode);

            throw $e;
        }
    }

    public function test_it_rejects_a_response_whose_declared_content_length_exceeds_the_limit(): void
    {
        config(['analysis.http.max_response_bytes' => 10]);

        Http::fake([
            'https://example.com/' => Http::response(str_repeat('a', 1000), 200, [
                'Content-Type' => 'text/html',
                'Content-Length' => '1000',
            ]),
        ]);

        try {
            $this->fetcher->fetch('https://example.com/');
            $this->fail('Expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame(AnalysisErrorCode::ResponseTooLarge, $e->errorCode);
        }
    }

    public function test_it_truncates_a_response_with_no_declared_length_that_exceeds_the_limit(): void
    {
        config(['analysis.http.max_response_bytes' => 10]);

        Http::fake([
            'https://example.com/' => Http::response(str_repeat('a', 1000), 200, ['Content-Type' => 'text/html']),
        ]);

        $result = $this->fetcher->fetch('https://example.com/');

        $this->assertSame(10, strlen($result->body));
    }

    /**
     * リダイレクト追従全体(最大 max_redirects+1 回のHTTPリクエスト)が
     * 単一の締切りを守ることの回帰テスト。修正前は各ホップごとに
     * total_timeout_secondsがリセットされていたため、リダイレクトが多い
     * サイトでは呼び出し元Jobの$timeoutを大きく超過し得た。
     */
    public function test_it_stops_following_redirects_once_the_overall_deadline_has_passed(): void
    {
        config(['analysis.http.total_timeout_seconds' => 0]);

        Http::fake([
            'https://example.com/a' => Http::response('', 301, ['Location' => 'https://example.com/b']),
            'https://example.com/b' => Http::response('<html>ok</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        try {
            $this->fetcher->fetch('https://example.com/a');
            $this->fail('Expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame(AnalysisErrorCode::RequestTimeout, $e->errorCode);
        }
    }

    /**
     * #B-1: 同期処理から短い締切りで1回だけ試したい呼び出し元
     * (LeadAnalysisController::selfUrlUnreachableStatus())向けの
     * $totalTimeoutSeconds引数。config('analysis.http.total_timeout_seconds')が
     * 十分大きくても、引数で渡した値が優先されることを確認する。
     */
    public function test_the_totalTimeoutSeconds_argument_overrides_the_configured_value(): void
    {
        config(['analysis.http.total_timeout_seconds' => 999]);

        Http::fake([
            'https://example.com/a' => Http::response('', 301, ['Location' => 'https://example.com/b']),
            'https://example.com/b' => Http::response('<html>ok</html>', 200, ['Content-Type' => 'text/html']),
        ]);

        try {
            $this->fetcher->fetch('https://example.com/a', totalTimeoutSeconds: 0);
            $this->fail('Expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame(AnalysisErrorCode::RequestTimeout, $e->errorCode);
        }
    }

    public function test_omitting_totalTimeoutSeconds_falls_back_to_the_configured_value(): void
    {
        config(['analysis.http.total_timeout_seconds' => 0]);

        Http::fake(['https://example.com/' => Http::response('<html>ok</html>', 200, ['Content-Type' => 'text/html'])]);

        try {
            $this->fetcher->fetch('https://example.com/');
            $this->fail('Expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame(AnalysisErrorCode::RequestTimeout, $e->errorCode);
        }
    }

    public function test_it_rejects_unsupported_content_types(): void
    {
        Http::fake([
            'https://example.com/' => Http::response('binary', 200, ['Content-Type' => 'application/octet-stream']),
        ]);

        try {
            $this->fetcher->fetch('https://example.com/', ['text/html']);
            $this->fail('Expected AnalysisException');
        } catch (AnalysisException $e) {
            $this->assertSame(AnalysisErrorCode::UnsupportedContentType, $e->errorCode);
        }
    }
}
