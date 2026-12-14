<?php

namespace Tests;

use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Broadcast;
use Tests\Support\RecordingBroadcaster;

abstract class TestCase extends BaseTestCase
{
    /** Credentials for the real Reverb (Pusher protocol) driver used in channel-auth tests. */
    protected const SOCKET_KEY = 'test-key';

    protected const SOCKET_SECRET = 'test-secret';

    /**
     * A real Sanctum token, sent as a bearer header the way the SPA does.
     * Unlike Sanctum::actingAs(), it can be revoked by /api/logout.
     */
    protected function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    /**
     * Treat the next request as a new client. Within one test, Laravel keeps the user
     * resolved by the previous request; without this, a revoked token would still pass.
     */
    protected function freshClient(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    /** Capture every broadcast instead of sending it anywhere. */
    protected function recordBroadcasts(): RecordingBroadcaster
    {
        $recorder = new RecordingBroadcaster;
        $this->useBroadcaster(fn () => $recorder);

        return $recorder;
    }

    /** Use the real Reverb driver (Pusher protocol) with test credentials, to check channel signatures. */
    protected function useSigningBroadcaster(): void
    {
        config(['broadcasting.connections.reverb' => [
            'driver' => 'reverb',
            'key' => self::SOCKET_KEY,
            'secret' => self::SOCKET_SECRET,
            'app_id' => 'test-app',
            'options' => ['host' => 'localhost', 'port' => 8080, 'scheme' => 'http', 'useTLS' => false],
        ]]);
        $this->switchBroadcaster('reverb');
    }

    /** @param  \Closure(): Broadcaster  $factory */
    protected function useBroadcaster(\Closure $factory): void
    {
        Broadcast::extend('test', $factory);
        config(['broadcasting.connections.test' => ['driver' => 'test']]);
        $this->switchBroadcaster('test');
    }

    private function switchBroadcaster(string $connection): void
    {
        config(['broadcasting.default' => $connection]);
        $this->app->make(BroadcastManager::class)->forgetDrivers();

        // Channel rules are registered on the driver instance, so register them on the new one.
        require base_path('routes/channels.php');
    }
}
