<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\EmailConfigService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\TestCase;

/**
 * With SMTP encryption set to "TLS" or "SSL", Erugo may only send over an
 * encrypted connection; "None" keeps the previous behaviour.
 */
class SmtpEncryptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function transportFor(?string $encryption, int $port): EsmtpTransport
    {
        foreach (['smtp_host' => 'smtp.example.com', 'smtp_port' => (string) $port, 'smtp_encryption' => $encryption] as $key => $value) {
            Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
        app(SettingsService::class)->clearCache();
        (new SettingsService())->clearCache();

        $transport = (new EmailConfigService())->configureMailer()->getSymfonyTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }

    private function startsWithTls(EsmtpTransport $transport): bool
    {
        $stream = $transport->getStream();
        $this->assertInstanceOf(SocketStream::class, $stream);

        return $stream->isTLS();
    }

    public function test_tls_on_a_submission_port_requires_starttls(): void
    {
        foreach ([587, 25, 2525] as $port) {
            $transport = $this->transportFor('tls', $port);

            $this->assertTrue($transport->isTlsRequired(), "TLS on port $port must not fall back to plain SMTP");
            $this->assertTrue($transport->isAutoTls());
            $this->assertFalse($this->startsWithTls($transport));
        }
    }

    public function test_tls_on_port_465_uses_implicit_tls(): void
    {
        $transport = $this->transportFor('tls', 465);

        $this->assertTrue($this->startsWithTls($transport));
        $this->assertTrue($transport->isTlsRequired());
    }

    public function test_ssl_on_a_submission_port_requires_starttls(): void
    {
        foreach ([587, 25] as $port) {
            $transport = $this->transportFor('ssl', $port);

            $this->assertTrue($transport->isTlsRequired(), "SSL on port $port must not fall back to plain SMTP");
            $this->assertFalse($this->startsWithTls($transport));
        }
    }

    public function test_ssl_on_port_465_uses_implicit_tls(): void
    {
        $transport = $this->transportFor('ssl', 465);

        $this->assertTrue($this->startsWithTls($transport));
        $this->assertTrue($transport->isTlsRequired());
    }

    public function test_upper_case_values_are_treated_the_same(): void
    {
        $this->assertTrue($this->transportFor('TLS', 587)->isTlsRequired());
        $this->assertTrue($this->transportFor('SSL', 587)->isTlsRequired());
    }

    public function test_none_does_not_require_tls(): void
    {
        foreach (['', 'none'] as $encryption) {
            $transport = $this->transportFor($encryption, 25);

            $this->assertFalse($transport->isTlsRequired());
            $this->assertFalse($this->startsWithTls($transport));
        }
    }

    public function test_none_on_port_465_still_uses_implicit_tls(): void
    {
        $transport = $this->transportFor('', 465);

        $this->assertTrue($this->startsWithTls($transport));
        $this->assertFalse($transport->isTlsRequired());
    }
}
