<?php

namespace Tests\Feature;

use App\Models\RecoveryPack;
use App\Models\Setting;
use App\Models\StockItem;
use App\Services\RecoveryPackService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Tests\TestCase;

class RecoveryPackMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_brevo_mailer_uses_the_brevo_api_transport(): void
    {
        config(['mail.mailers.brevo.key' => 'test-api-key']);

        $this->assertInstanceOf(
            BrevoApiTransport::class,
            Mail::mailer('brevo')->getSymfonyTransport()
        );
    }

    public function test_generated_pack_is_stored_on_the_default_disk(): void
    {
        config(['filesystems.default' => 'local']);
        Storage::fake('local');
        Setting::create([
            'setting_key' => 'pack_password',
            'value' => Crypt::encryptString('test-pack-password'),
        ]);
        StockItem::create([
            'name' => 'Test milk',
            'unit' => 'bottle',
            'quantity' => 2,
            'expiry_date' => '2026-12-31',
        ]);

        $pack = app(RecoveryPackService::class)->generatePack();

        Storage::disk('local')->assertExists($pack->file_ref);
        $this->assertSame($pack->size, Storage::disk('local')->size($pack->file_ref));
    }

    public function test_email_is_not_reported_as_sent_when_brevo_is_not_configured(): void
    {
        config([
            'mail.default' => 'log',
            'mail.mailers.brevo.key' => null,
        ]);
        Setting::create([
            'setting_key' => 'owner_email',
            'value' => 'owner@example.com',
        ]);
        $pack = RecoveryPack::create([
            'type' => 'manual',
            'status' => 'generated',
            'file_ref' => 'recovery_packs/test.zip',
            'checksum' => 'test',
        ]);

        $result = app(RecoveryPackService::class)->sendPackWithRetry($pack);

        $this->assertSame('failed', $result->status);
        $this->assertSame(0, $result->attempts);
        $this->assertStringContainsString('Brevo is not configured', $result->error_message);
    }

    public function test_pack_generation_requires_a_configured_password(): void
    {
        $this->expectException(RuntimeException::class);

        app(RecoveryPackService::class)->generatePack();
    }
}
