<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\LicenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

/**
 * A licence key pasted with a typo or extra characters must be turned down,
 * not saved as a licence string: that string is in the public app config,
 * and saving it would also remove the working key.
 */
class LicenceKeyInputTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'erugo_lk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const LICENCE = 'c2lnbmVkLWxpY2VuY2U=';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed();

        config(['erugo.licence_url' => 'https://licences.test']);
        Setting::where('key', 'application_url')->update(['value' => 'https://files.acme.com']);
        Cache::flush();

        Http::fake(['licences.test/*' => Http::response([
            'licence' => self::LICENCE,
            'domain' => 'files.acme.com',
            'expires_at' => '2027-01-04T12:00:00Z',
            'paid_until' => '2027-11-01T00:00:00Z',
            'refresh_after_seconds' => 86400,
        ])]);
    }

    private function admin(): array
    {
        $admin = User::createAccount([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => 'password',
        ], ['active' => true, 'admin' => true]);

        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
        $this->app['tymon.jwt.auth']->unsetToken();

        return ['Authorization' => 'Bearer ' . JWTAuth::fromUser($admin->fresh())];
    }

    private function stored(string $key): string
    {
        return (string) Setting::where('key', $key)->value('value');
    }

    private function storedKey(): ?string
    {
        $value = $this->stored('licence_key');

        return $value === '' ? null : Crypt::decryptString($value);
    }

    /** @return array<string, string> */
    private function mistypedKeys(): array
    {
        return [
            'trailing full stop' => self::KEY . '.',
            'in quotes' => '"' . self::KEY . '"',
            'with a label' => 'Licence key: ' . self::KEY,
            'one character too many' => self::KEY . 'A',
            'one character too few' => substr(self::KEY, 0, -1),
            'upper-case prefix' => 'ERUGO_LK_' . substr(self::KEY, 9),
        ];
    }

    private function assertNothingPublished(): void
    {
        $this->app['auth']->forgetGuards();
        $public = (string) $this->getJson('/api/app/v1/config')->json('data.licence');
        $this->assertStringNotContainsStringIgnoringCase('erugo_lk_', $public);
    }

    public function test_the_settings_screen_turns_down_a_mistyped_key_and_keeps_the_working_one(): void
    {
        $headers = $this->admin();
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'licence_key', 'value' => self::KEY],
        ]], $headers)->assertOk();

        foreach ($this->mistypedKeys() as $case => $value) {
            $response = $this->putJson('/api/settings', ['settings' => [
                ['key' => 'licence_key', 'value' => $value],
            ]], $headers);

            $response->assertStatus(422);
            $this->assertSame(LicenceService::MISTYPED_KEY, $response->json('message'), $case);
            $this->assertSame(self::KEY, $this->storedKey(), $case);
            $this->assertSame(self::LICENCE, $this->stored('licence'), $case);
            $this->assertNothingPublished();
        }
    }

    public function test_the_app_api_turns_down_a_mistyped_key_and_keeps_the_working_one(): void
    {
        $headers = $this->admin();
        $this->putJson('/api/app/v1/settings/licence', ['licence' => self::KEY], $headers)->assertOk();

        foreach ($this->mistypedKeys() as $case => $value) {
            $this->putJson('/api/app/v1/settings/licence', ['licence' => $value], $headers)
                ->assertStatus(422)
                ->assertJsonPath('errors.licence.0', LicenceService::MISTYPED_KEY);

            $this->assertSame(self::KEY, $this->storedKey(), $case);
            $this->assertSame(self::LICENCE, $this->stored('licence'), $case);
            $this->assertNothingPublished();
        }
    }

    public function test_a_mistyped_key_is_not_saved_when_no_key_is_stored_yet(): void
    {
        $headers = $this->admin();

        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'licence_key', 'value' => self::KEY . '.'],
        ]], $headers)->assertStatus(422);
        $this->putJson('/api/app/v1/settings/licence', ['licence' => self::KEY . '.'], $headers)
            ->assertStatus(422);

        $this->assertSame('', $this->stored('licence'));
        $this->assertNull($this->storedKey());
        Http::assertNothingSent();
        $this->assertNothingPublished();
    }

    public function test_keys_and_licence_strings_are_still_taken(): void
    {
        $headers = $this->admin();

        // Surrounding white space is fine for a key.
        $this->putJson('/api/settings', ['settings' => [
            ['key' => 'licence_key', 'value' => '  ' . self::KEY . "\n"],
        ]], $headers)->assertOk();
        $this->assertSame(self::KEY, $this->storedKey());

        $this->putJson('/api/app/v1/settings/licence', ['licence' => 'a-licence-pasted-by-hand'], $headers)
            ->assertOk();
        $this->assertSame('a-licence-pasted-by-hand', $this->stored('licence'));
        $this->assertNull($this->storedKey());
    }
}
