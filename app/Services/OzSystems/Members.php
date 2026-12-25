<?php

namespace App\Services\OzSystems;

use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * The people OzBays knows about: a temporary, encrypted copy of what OzSystems sends, replaced every five minutes and
 * thrown away after a day without one. Nothing about a person is stored anywhere else in OzBays but their CID.
 */
class Members
{
    private const KEY = 'ozsystems:members';

    private const RETRY = 'ozsystems:retry';

    /** There while the copy is new enough, so that most requests need not decrypt everyone to find out. */
    private const FRESH = 'ozsystems:fresh';

    private const FRESH_MINUTES = 5.5;

    private const KEEP_HOURS = 24;

    /** @var array{fetched_at: ?int, accounts: array<int, array<string, mixed>>}|null */
    private ?array $copy = null;

    private bool $loaded = false;

    public function __construct(private OzSystemsClient $ozsystems) {}

    /** Anyone, including suspended accounts. */
    public function find(int $cid): ?User
    {
        $account = $this->copy()['accounts'][$cid] ?? null;

        return $account === null ? null : User::fromAccount($account);
    }

    /** @return Collection<int, User> everyone with an active account */
    public function active(): Collection
    {
        return collect($this->copy()['accounts'] ?? [])
            ->filter(fn (array $account) => $account['active'])
            ->map(fn (array $account) => User::fromAccount($account))
            ->values();
    }

    /** @return Collection<int, string> roles held by at least one active member */
    public function roles(): Collection
    {
        return $this->active()->flatMap(fn (User $user) => $user->roleNames())->unique()->sort()->values();
    }

    /** False when there is no copy at all, so nobody's choices are known. */
    public function available(): bool
    {
        return ($this->copy()['fetched_at'] ?? null) !== null;
    }

    public function minutesOld(): float
    {
        $fetchedAt = $this->copy()['fetched_at'] ?? null;

        return $fetchedAt === null ? INF : (now()->getTimestamp() - $fetchedAt) / 60;
    }

    /** True when attributes are too old to trust. */
    public function isStale(): bool
    {
        return OzSystemsClient::connected() && $this->minutesOld() > config('ozsystems.stale_after_minutes');
    }

    /**
     * Save someone's settings in OzSystems, then in this copy so they count straight away.
     *
     * @param  array<string, int>  $settings
     *
     * @throws RuntimeException when OzSystems did not save them; nothing is changed here either
     */
    public function saveSettings(int $cid, array $settings): User
    {
        return $this->signedIn($this->ozsystems->saveSettings($cid, $settings));
    }

    /** Add or update one person, from them signing in or changing their settings. */
    public function signedIn(array $account): User
    {
        return $this->write(function (?array $copy) use ($account) {
            $copy ??= ['fetched_at' => null, 'accounts' => []];
            $copy['accounts'][$account['cid']] = ['signed_in_at' => now()->getTimestamp()] + $account;

            return $copy;
        })->find($account['cid']);
    }

    /**
     * Replace the copy with what OzSystems has now.
     *
     * @return array{accounts: int, removed: int}|null null if that is already happening
     *
     * @throws RuntimeException when OzSystems cannot be read, or would remove too many people
     */
    public function refresh(bool $force = false): ?array
    {
        $lock = Cache::lock('ozsystems:sync', 120);

        if (! $lock->get()) {
            return null;
        }

        try {
            $startedAt = now()->getTimestamp();
            $accounts = array_column($this->ozsystems->accounts(), null, 'cid');
            $removed = 0;

            $this->write(function (?array $copy) use ($startedAt, $force, &$accounts, &$removed) {
                foreach ($copy['accounts'] ?? [] as $cid => $account) {
                    // Signed in while this was being read, so newer than what was read
                    if (($account['signed_in_at'] ?? 0) >= $startedAt) {
                        $accounts[$cid] = $account;
                    }
                }

                $removed = count(array_diff_key(array_filter($copy['accounts'] ?? [], fn ($account) => $account['active']), $accounts));

                if (! $force && $removed > (int) config('ozsystems.max_removed')) {
                    throw new RuntimeException("Account sync stopped: it would remove {$removed} people. Nothing was changed. Use --force if that is right.");
                }

                return ['fetched_at' => $startedAt, 'accounts' => $accounts];
            });

            return ['accounts' => count($accounts), 'removed' => $removed];
        } finally {
            $lock->release();
        }
    }

    /** A backup for the scheduler, run after a page has been sent. */
    public function refreshIfDue(): void
    {
        if (OzSystemsClient::connected() && ! Cache::has(self::FRESH) && $this->minutesOld() > self::FRESH_MINUTES) {
            $this->tryRefresh();
        }
    }

    private function copy(): ?array
    {
        if (! $this->loaded) {
            $this->loaded = true;
            $this->copy = $this->read();

            if ($this->copy === null && OzSystemsClient::connected()) {
                $this->tryRefresh();
            }
        }

        return $this->copy;
    }

    /** At most once a minute, so that an outage does not slow every page down. */
    private function tryRefresh(): void
    {
        if (! Cache::add(self::RETRY, true, 60)) {
            return;
        }

        try {
            $this->refresh();
        } catch (RuntimeException $e) {
            report($e);
        }
    }

    private function read(): ?array
    {
        $stored = Cache::get(self::KEY);

        try {
            return is_string($stored) ? json_decode(Crypt::decryptString($stored), true) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    private function write(callable $change): self
    {
        Cache::lock(self::KEY.':write', 10)->block(5, function () use ($change) {
            $copy = $change($this->read());
            $until = now()->setTimestamp($copy['fetched_at'] ?? now()->getTimestamp())->addHours(self::KEEP_HOURS);

            Cache::put(self::KEY, Crypt::encryptString(json_encode($copy, JSON_THROW_ON_ERROR)), $until);

            if ($copy['fetched_at'] !== null) {
                Cache::put(self::FRESH, true, now()->setTimestamp($copy['fetched_at'])->addSeconds((int) (self::FRESH_MINUTES * 60)));
            }

            $this->copy = $copy;
            $this->loaded = true;
        });

        return $this;
    }
}
