<?php

namespace Soflyy\WpaiTelemetry\Tests;

use PHPUnit\Framework\TestCase;
use Soflyy\WpaiTelemetry\Client;
use Soflyy\WpaiTelemetry\ErrorInfo;
use Soflyy\WpaiTelemetry\Redactor;

final class RedactorTest extends TestCase
{
    protected function setUp(): void
    {
        \WP::reset();
        Client::forget();
    }

    public function test_feed_url_userinfo_and_query_values_are_removed_but_shape_is_kept()
    {
        $out = Redactor::scrub('Could not download https://admin:hunter2@feeds.example.com/export/products.xml?api_key=abc123&page=2#top: 401');
        $this->assertSame('Could not download https://feeds.example.com/export/products.xml?api_key=[redacted]&page=[redacted]: 401', $out);
        $this->assertStringNotContainsString('hunter2', $out);
    }

    public function test_ftp_userinfo_is_removed()
    {
        $this->assertSame('Login failed for ftp://files.example.com/in/a.csv', Redactor::scrub('Login failed for ftp://bob:s3cret@files.example.com/in/a.csv'));
    }

    public function test_wp_content_absolute_paths_become_relative()
    {
        $out = Redactor::scrub('Uncaught Error in /var/www/vhosts/acme-shop.com/htdocs/wp-content/plugins/wp-all-import-pro/classes/import.php on line 88');
        $this->assertSame('Uncaught Error in wp-content/plugins/wp-all-import-pro/classes/import.php on line 88', $out);
    }

    public function test_other_absolute_paths_reduce_to_basename()
    {
        $out = Redactor::scrub('fopen(/home/jsmith/imports/customers-2026.csv): failed to open stream');
        $this->assertSame('fopen(customers-2026.csv): failed to open stream', $out);
        $this->assertSame('Cannot read [path]', Redactor::scrub('Cannot read C:\\Users\\jsmith\\Desktop\\data.csv'));
    }

    public function test_sql_literals_are_replaced()
    {
        $out = Redactor::scrub("WordPress database error Duplicate entry 'jane.doe@example.com' for key 'wp_users.user_email' for query INSERT INTO wp_users (user_login, user_pass) VALUES ('jane', 'p@ss w0rd')");
        $this->assertStringNotContainsString('jane', $out);
        $this->assertStringNotContainsString('p@ss', $out);
        $this->assertStringContainsString('Duplicate entry', $out);
        $this->assertStringContainsString('INSERT INTO wp_users', $out);
    }

    public function test_apostrophes_in_prose_survive()
    {
        $this->assertSame("Can't open the file", Redactor::scrub("Can't open the file"));
    }

    public function test_secret_key_value_pairs_bearer_tokens_and_long_runs()
    {
        $out = Redactor::scrub('Request failed: Authorization: Bearer abcDEF123456789xyz token=zzz999 password: "pa ss" secret_key=\'q\' X-Api-Key: k123');
        foreach (['abcDEF', 'zzz999', 'pa ss', 'k123'] as $leak) {
            $this->assertStringNotContainsString($leak, $out);
        }
        $out = Redactor::scrub('sig 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08 and QUJDREVGR0hJSktMTU5PUFFSU1RVVldYWVowMTIzNDU2Nzg5 end');
        $this->assertSame('sig [redacted] and [redacted] end', $out);
        $this->assertStringContainsString('[redacted]', Redactor::scrub('eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTYifQ.SflKxwRJSMeKKF2QT4fw'));
    }

    public function test_emails_and_ips_are_removed()
    {
        $out = Redactor::scrub('Mail to alice@example.org refused by 203.0.113.42 and 2001:db8:85a3::8a2e:370:7334');
        $this->assertSame('Mail to [email] refused by [ip] and [ip]', $out);
    }

    public function test_ordinary_messages_and_times_are_unchanged()
    {
        $message = 'Invalid customer Alice Smith; formula system($_GET[x]) at 12:30:45, 3 of 10 records';
        $this->assertSame($message, Redactor::scrub($message));
        $this->assertSame('Call to undefined function wpai_foo()', Redactor::scrub('Call to undefined function wpai_foo()'));
    }

    public function test_length_is_capped_and_whitespace_collapsed()
    {
        $out = Redactor::scrub(str_repeat("word \n", 500), 100);
        $this->assertSame(103, strlen($out));
        $this->assertStringEndsWith('...', $out);
        $this->assertStringNotContainsString("\n", $out);
    }

    public function test_error_info_scrubs_exception_and_string_errors_before_queueing()
    {
        $info = ErrorInfo::from(new \RuntimeException('Fetch https://u:p@h.example.com/f.xml?token=abc failed at /srv/www/site/wp-content/uploads/x.xml'), dirname(__DIR__), 'source_error');
        $this->assertSame('Fetch https://h.example.com/f.xml?token=[redacted] failed at wp-content/uploads/x.xml', $info['private']['error_raw']);
        $string = ErrorInfo::from('mail bob@example.com api_key=zz', dirname(__DIR__));
        $this->assertSame('mail [email] api_key=[redacted]', $string['private']['error_raw']);
    }

    /** @dataProvider endpoints */
    public function test_filtered_endpoint_must_be_https_or_local_http($filtered, $expected)
    {
        add_filter('wpai_telemetry_endpoint', function () use ($filtered) {
            return $filtered;
        });
        $this->assertSame($expected, Client::endpoint());
    }

    public static function endpoints()
    {
        $default = Client::DEFAULT_ENDPOINT;

        return [
            'https accepted' => ['https://telemetry.example.com/v1/events', 'https://telemetry.example.com/v1/events'],
            'plain http refused' => ['http://telemetry.example.com/v1/events', $default],
            'localhost http allowed' => ['http://localhost:8080/events', 'http://localhost:8080/events'],
            'loopback http allowed' => ['http://127.0.0.1/events', 'http://127.0.0.1/events'],
            'lookalike host refused' => ['http://localhost.evil.example/events', $default],
            'userinfo refused' => ['https://u:p@telemetry.example.com/e', $default],
            'other scheme refused' => ['ftp://telemetry.example.com/e', $default],
            'empty refused' => ['', $default],
        ];
    }
}
