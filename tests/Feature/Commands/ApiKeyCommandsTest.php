<?php

declare(strict_types=1);

use App\Console\Commands\ApiKeyRevokeCommand;
use App\Models\ApiKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

use function Pest\Laravel\{assertDatabaseCount, assertDatabaseHas};

uses(RefreshDatabase::class);

// --- apikey:create ---

test('create command creates api key', function (): void {
    $this->artisan('apikey:create', ['name' => 'Test Key'])
        ->assertExitCode(0)
        ->expectsOutputToContain('API key created successfully');

    assertDatabaseCount('api_keys', 1);
    assertDatabaseHas('api_keys', ['name' => 'Test Key']);
});

test('create command outputs key', function (): void {
    $this->artisan('apikey:create', ['name' => 'My Key'])
        ->assertExitCode(0)
        ->expectsOutputToContain('Key:');
});

test('create command accepts a rate limit', function (): void {
    $this->artisan('apikey:create', ['name' => 'Webmail', '--rate-limit' => '5000'])
        ->assertExitCode(0)
        ->expectsOutputToContain('5000');

    assertDatabaseHas('api_keys', ['name' => 'Webmail', 'rate_limit' => 5000]);
});

test('create command rejects an invalid rate limit', function (): void {
    $this->artisan('apikey:create', ['name' => 'Webmail', '--rate-limit' => 'lots'])
        ->assertExitCode(1);

    assertDatabaseCount('api_keys', 0);
});

test('create command rejects a rate limit the column cannot hold', function (string $rateLimit): void {
    $this->artisan('apikey:create', ['name' => 'Webmail', '--rate-limit' => $rateLimit])
        ->assertExitCode(1);

    assertDatabaseCount('api_keys', 0);
})->with([
    'just above the column' => '4294967296',
    'beyond PHP_INT_MAX' => '99999999999999999999',
    'zero' => '0',
]);

test('create command accepts the largest rate limit the column holds', function (): void {
    $this->artisan('apikey:create', ['name' => 'Webmail', '--rate-limit' => '4294967295'])
        ->assertExitCode(0);

    assertDatabaseHas('api_keys', ['name' => 'Webmail', 'rate_limit' => 4294967295]);
});

test('create command rejects an empty name', function (string $name): void {
    $this->artisan('apikey:create', ['name' => $name])
        ->assertExitCode(1)
        ->expectsOutputToContain('name');

    assertDatabaseCount('api_keys', 0);
})->with([
    'empty' => '',
    'whitespace only' => " \t ",
]);

test('create command rejects a name longer than the column', function (): void {
    $this->artisan('apikey:create', ['name' => str_repeat('é', 256)])
        ->assertExitCode(1);

    assertDatabaseCount('api_keys', 0);
});

test('create command trims the name', function (): void {
    $this->artisan('apikey:create', ['name' => '  Webmail  '])
        ->assertExitCode(0);

    assertDatabaseHas('api_keys', ['name' => 'Webmail']);
});

// --- apikey:limit ---

test('limit command sets the rate limit', function (): void {
    $apiKey = ApiKey::generate('Webmail');

    $this->artisan('apikey:limit', ['id' => $apiKey->id, 'max' => '2500'])
        ->assertExitCode(0)
        ->expectsOutputToContain('2500');

    expect($apiKey->fresh()->rate_limit)->toBe(2500);
});

test('limit command restores the global default', function (): void {
    $apiKey = ApiKey::generate('Webmail', rateLimit: 2500);

    $this->artisan('apikey:limit', ['id' => $apiKey->id, 'max' => 'default'])
        ->assertExitCode(0)
        ->expectsOutputToContain('global rate limit');

    expect($apiKey->fresh()->rate_limit)->toBeNull();
});

test('limit command rejects a rate limit the column cannot hold', function (string $max): void {
    $apiKey = ApiKey::generate('Webmail', rateLimit: 2500);

    $this->artisan('apikey:limit', ['id' => $apiKey->id, 'max' => $max])
        ->assertExitCode(1);

    expect($apiKey->fresh()->rate_limit)->toBe(2500);
})->with([
    'just above the column' => '4294967296',
    'beyond PHP_INT_MAX' => '99999999999999999999',
    'zero' => '0',
    'not a number' => 'lots',
]);

test('limit command fails for unknown key', function (): void {
    $this->artisan('apikey:limit', ['id' => 999, 'max' => '10'])
        ->assertExitCode(1)
        ->expectsOutputToContain('not found');
});

// --- apikey:list ---

test('list command shows no keys message', function (): void {
    $this->artisan('apikey:list')
        ->assertExitCode(0)
        ->expectsOutputToContain('No API keys found');
});

test('list command shows active keys', function (): void {
    ApiKey::generate('Key One');
    ApiKey::generate('Key Two');

    $this->artisan('apikey:list')
        ->assertExitCode(0)
        ->expectsOutputToContain('Key One')
        ->expectsOutputToContain('Key Two');
});

test('list command hides revoked by default', function (): void {
    ApiKey::generate('Active Key');
    $revoked = ApiKey::generate('Revoked Key');
    $revoked->revoke();

    $this->artisan('apikey:list')
        ->assertExitCode(0)
        ->expectsOutputToContain('Active Key')
        ->doesntExpectOutputToContain('Revoked Key');
});

test('list command with revoked option', function (): void {
    ApiKey::generate('Active Key');
    $revoked = ApiKey::generate('Revoked Key');
    $revoked->revoke();

    $this->artisan('apikey:list', ['--revoked' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('Revoked Key')
        ->doesntExpectOutputToContain('Active Key');
});

test('list command with all option', function (): void {
    ApiKey::generate('Active Key');
    $revoked = ApiKey::generate('Revoked Key');
    $revoked->revoke();

    $this->artisan('apikey:list', ['--all' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('Active Key')
        ->expectsOutputToContain('Revoked Key');
});

// --- apikey:revoke ---

test('revoke command revokes key', function (): void {
    $apiKey = ApiKey::generate('Test Key');

    $this->artisan('apikey:revoke', ['id' => $apiKey->id])
        ->expectsConfirmation(
            "Are you sure you want to revoke the API key 'Test Key'?",
            'yes',
        )
        ->assertExitCode(0)
        ->expectsOutputToContain('has been revoked');

    $apiKey->refresh();
    expect($apiKey->revoked_at)->not->toBeNull();
});

test('revoke command cancel', function (): void {
    $apiKey = ApiKey::generate('Test Key');

    $this->artisan('apikey:revoke', ['id' => $apiKey->id])
        ->expectsConfirmation(
            "Are you sure you want to revoke the API key 'Test Key'?",
            'no',
        )
        ->assertExitCode(0)
        ->expectsOutputToContain('cancelled');

    $apiKey->refresh();
    expect($apiKey->revoked_at)->toBeNull();
});

test('revoke command with nonexistent id', function (): void {
    $this->artisan('apikey:revoke', ['id' => 999])
        ->assertExitCode(1)
        ->expectsOutputToContain('not found');
});

test('revoke command with already revoked key', function (): void {
    $apiKey = ApiKey::generate('Test Key');
    $apiKey->revoke();

    $this->artisan('apikey:revoke', ['id' => $apiKey->id])
        ->assertExitCode(0)
        ->expectsOutputToContain('already revoked');
});

test('revoke command with force skips the confirmation', function (): void {
    $apiKey = ApiKey::generate('Test Key');

    $this->artisan('apikey:revoke', ['id' => $apiKey->id, '--force' => true])
        ->assertExitCode(0)
        ->expectsOutputToContain('has been revoked');

    expect($apiKey->fresh()->revoked_at)->not->toBeNull();
});

test('revoke command fails without force when not interactive', function (): void {
    $apiKey = ApiKey::generate('Test Key');

    $this->artisan('apikey:revoke', ['id' => $apiKey->id, '--no-interaction' => true])
        ->assertExitCode(1)
        ->expectsOutputToContain('--force');

    expect($apiKey->fresh()->revoked_at)->toBeNull();
});

test('revoke command fails without force when standard input ends', function (): void {
    $apiKey = ApiKey::generate('Test Key');

    // The real question helper reads from an empty stream, as it does when
    // a script runs the command with nothing on standard input.
    $input = new ArrayInput(['id' => (string) $apiKey->id]);
    $input->setStream(fopen('php://memory', 'r'));
    $output = new BufferedOutput();

    $command = app(ApiKeyRevokeCommand::class);
    $command->setLaravel(app());

    expect($command->run($input, $output))->toBe(1)
        ->and($output->fetch())->toContain('--force')
        ->and($apiKey->fresh()->revoked_at)->toBeNull();
});
