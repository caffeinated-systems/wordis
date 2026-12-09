<?php

declare(strict_types=1);

use App\Models\User;
use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Exceptions;
use Psr\Http\Message\RequestInterface;
use WorkOS\Exception\BadRequestException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertAuthenticatedAs;
use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\withSession;

test('a guest is sent to AuthKit to log in', function () {
    get('/login')
        ->assertRedirectContains('https://api.workos.com/user_management/authorize')
        ->assertRedirectContains('client_id=client_test')
        ->assertSessionHas('state');
});

test('a guest is sent to AuthKit\'s sign-up screen to create an account', function () {
    get('/login?signup=1')->assertRedirectContains('screen_hint=sign-up');
});

test('the callback registers and signs in a new player', function () {
    workOsAuthenticates('the-code', 'user_new', 'ada@example.com');

    withSession(['state' => json_encode(['state' => 'abc'])])
        ->get('/authenticate?code=the-code&state='.urlencode(json_encode(['state' => 'abc'])))
        ->assertRedirect('/');

    $user = User::sole();
    expect($user->workos_id)->toBe('user_new')
        ->and($user->email)->toBe('ada@example.com')
        ->and($user->password)->toBeNull();
    assertAuthenticatedAs($user);
});

test('the callback signs in an existing player by their WorkOS id', function () {
    $user = User::factory()->create(['workos_id' => 'user_existing', 'email' => 'old@example.com']);
    workOsAuthenticates('the-code', 'user_existing', 'new@example.com');

    withSession(['state' => json_encode(['state' => 'abc'])])
        ->get('/authenticate?code=the-code&state='.urlencode(json_encode(['state' => 'abc'])))
        ->assertRedirect('/');

    assertDatabaseCount('users', 1);
    assertAuthenticatedAs($user);
});

test('a WorkOS error at the callback is reported and the player is sent home as a guest', function () {
    Exceptions::fake();
    fakeWorkOs()->shouldReceive('handle')->once()->andReturn(new Response(400, [], json_encode(['error' => 'invalid_grant'])));

    withSession(['state' => json_encode(['state' => 'abc'])])
        ->get('/authenticate?code=expired&state='.urlencode(json_encode(['state' => 'abc'])))
        ->assertRedirect('/');

    assertGuest();
    Exceptions::assertReported(BadRequestException::class);
});

test('the callback refuses a state that does not match the session', function () {
    withSession(['state' => json_encode(['state' => 'abc'])])
        ->get('/authenticate?code=the-code&state='.urlencode(json_encode(['state' => 'forged'])))
        ->assertForbidden();

    assertGuest();
});

test('the callback refuses a code when no login is pending', function () {
    get('/authenticate?code=attackers-code')->assertForbidden();

    assertGuest();
});

test('the callback refuses a state that is not a string', function () {
    withSession(['state' => json_encode(['state' => 'abc'])])
        ->get('/authenticate?code=the-code&state[]=abc')
        ->assertForbidden();

    assertGuest();
});

test('a player whose email another player used to have can sign up', function () {
    User::factory()->create(['workos_id' => 'user_moved_on', 'email' => 'ada@example.com']);
    workOsAuthenticates('the-code', 'user_new', 'ada@example.com');

    withSession(['state' => json_encode(['state' => 'abc'])])
        ->get('/authenticate?code=the-code&state='.urlencode(json_encode(['state' => 'abc'])))
        ->assertRedirect('/');

    assertAuthenticatedAs(User::firstWhere('workos_id', 'user_new'));
});

test('a player who cancels on AuthKit is sent home without asking WorkOS for a code', function () {
    fakeWorkOs()->shouldNotReceive('handle');

    withSession(['state' => json_encode(['state' => 'abc'])])
        ->get('/authenticate?error=access_denied&state='.urlencode(json_encode(['state' => 'abc'])))
        ->assertRedirect('/');

    assertGuest();
});

test('logging out signs the player out', function () {
    actingAs(User::factory()->create());

    post('/logout')->assertRedirect('/');

    assertGuest();
});

test('logging out also ends the player\'s WorkOS session', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $publicKey = openssl_pkey_get_details($key)['rsa'];
    $accessToken = JWT::encode(['sid' => 'session_abc', 'exp' => now()->addHour()->timestamp], $key, 'RS256', 'key_1');
    fakeWorkOs()->shouldReceive('handle')
        ->once()
        ->withArgs(fn (RequestInterface $request): bool => (string) $request->getUri() === 'https://api.workos.com/sso/jwks/'.config('services.workos.client_id'))
        ->andReturn(new Response(200, ['Content-Type' => 'application/json'], json_encode(['keys' => [[
            'alg' => 'RS256',
            'kty' => 'RSA',
            'use' => 'sig',
            'x5c' => ['certificate'],
            'n' => JWT::urlsafeB64Encode($publicKey['n']),
            'e' => JWT::urlsafeB64Encode($publicKey['e']),
            'kid' => 'key_1',
            'x5t#S256' => 'thumbprint',
        ]]])));

    actingAs(User::factory()->create())
        ->withSession(['workos_access_token' => $accessToken, 'workos_refresh_token' => 'refresh-token'])
        ->post('/logout')
        ->assertRedirect('https://api.workos.com/user_management/sessions/logout?session_id=session_abc');

    assertGuest();
});

test('a guest whose session already ended is sent home by log out', function () {
    post('/logout')->assertRedirect('/');

    assertGuest();
});
