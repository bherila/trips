<?php

namespace App\Domain\Mail;

use App\Models\AiKey;
use App\Models\SharedAiKey;
use App\Models\User;
use Bherila\GenAiLaravel\Clients\GenAiClientFactory;
use Bherila\GenAiLaravel\Contracts\GenAiClient;
use Bherila\GenAiLaravel\Credentials\AnthropicCredentials;
use Bherila\GenAiLaravel\Credentials\GeminiCredentials;
use Bherila\GenAiLaravel\Credentials\MetaCredentials;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * The key that reads a person's emails: their own, or else the site's while they are under its daily
 * limit. Nobody ever uses another person's.
 */
final readonly class ReaderKey
{
    private function __construct(private User $user, private AiSource $source, public GenAiClient $client) {}

    public static function source(User $user): AiSource
    {
        if (AiKey::query()->whereKey($user->id)->exists()) {
            return AiSource::Own;
        }
        $shared = SharedAiKey::current();

        return match (true) {
            $shared === null || ! AiSpend::knowsPrice($shared->provider) => AiSource::None,
            AiSpend::hasAllowance($user, $shared) => AiSource::Shared,
            default => AiSource::LimitReached,
        };
    }

    /** @throws CannotRead */
    public static function of(User $user): self
    {
        $source = self::source($user);
        $saved = match ($source) {
            AiSource::Own => AiKey::query()->findOrFail($user->id),
            AiSource::Shared => SharedAiKey::query()->findOrFail(SharedAiKey::ID),
            AiSource::LimitReached => throw new CannotRead($user->name.' has used today\'s allowance of this site\'s AI key. Try again tomorrow, or add your own key in Settings.'),
            AiSource::None => throw new CannotRead($user->name.' has no AI key yet. Anyone who can edit this trip can add their own in Settings, then try again.'),
        };
        try {
            $credentials = match ($saved->provider) {
                'anthropic' => new AnthropicCredentials(apiKey: $saved->key),
                'gemini' => new GeminiCredentials(apiKey: $saved->key),
                'meta' => new MetaCredentials(apiKey: $saved->key),
                default => throw new CannotRead('The saved AI key is for a service this site does not know.'),
            };
        } catch (DecryptException) {
            throw new CannotRead($source === AiSource::Own
                ? $user->name.'\'s AI key can no longer be read. They can add it again in Settings.'
                : 'This site\'s AI key can no longer be read. An administrator needs to add it again.');
        }

        return new self($user, $source, GenAiClientFactory::make(credentials: $credentials));
    }

    public function refused(): CannotRead
    {
        return new CannotRead($this->source === AiSource::Own
            ? $this->user->name.'\'s AI key was refused. They can replace it in Settings.'
            : 'This site\'s AI key was refused. An administrator needs to replace it.');
    }

    public function isShared(): bool
    {
        return $this->source === AiSource::Shared;
    }
}
