<?php

use Escalated\Laravel\Mail\MailboxLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/** Reports a write that changed nothing as failed, as the database store does on MySQL. */
class UnchangedWriteStore extends ArrayStore
{
    public function put($key, $value, $seconds)
    {
        $same = $this->get($key) === $value;

        return parent::put($key, $value, $seconds) && ! $same;
    }
}

/** Drops every write. */
class ForgetfulStore extends ArrayStore
{
    public function put($key, $value, $seconds)
    {
        return false;
    }
}

/** A store without locks, where another process may write right after this one. */
class LocklessStore implements Store
{
    public ?string $writtenByOther = null;

    private ArrayStore $store;

    public function __construct()
    {
        $this->store = new ArrayStore;
    }

    public function get($key)
    {
        return $this->store->get($key);
    }

    public function put($key, $value, $seconds)
    {
        return $this->store->put($key, $this->writtenByOther ?? $value, $seconds);
    }

    public function many(array $keys)
    {
        return $this->store->many($keys);
    }

    public function putMany(array $values, $seconds)
    {
        return $this->store->putMany($values, $seconds);
    }

    public function increment($key, $value = 1)
    {
        return $this->store->increment($key, $value);
    }

    public function decrement($key, $value = 1)
    {
        return $this->store->decrement($key, $value);
    }

    public function forever($key, $value)
    {
        return $this->store->forever($key, $value);
    }

    public function touch($key, $seconds)
    {
        return true;
    }

    public function forget($key)
    {
        return $this->store->forget($key);
    }

    public function flush()
    {
        return $this->store->flush();
    }

    public function getPrefix()
    {
        return '';
    }
}

function lockStore(Store $store): Store
{
    Cache::extend('lock-test', fn () => Cache::repository($store));
    config(['cache.default' => 'lock-test', 'cache.stores.lock-test' => ['driver' => 'lock-test']]);

    return $store;
}

/** One holder at a time, renewals in the same second included, and expiry. */
function expectExclusive(): void
{
    test()->freezeTime();
    $first = new MailboxLock(['imap.example.com', '993', 'support', 'INBOX']);
    $second = new MailboxLock(['imap.example.com', '993', 'support', 'INBOX']);

    expect($first->acquire())->toBeTrue()
        ->and($first->renew())->toBeTrue()
        ->and($first->renew())->toBeTrue()
        ->and($second->acquire())->toBeFalse()
        ->and($second->renew())->toBeFalse();

    $second->release();
    expect($first->renew())->toBeTrue();

    test()->travel(MailboxLock::HOLD_MINUTES + 1)->minutes();
    expect($first->renew())->toBeFalse()->and($second->acquire())->toBeTrue()->and($first->renew())->toBeFalse();

    $second->release();
    expect($first->acquire())->toBeTrue();
}

it('holds a mailbox in the database cache', function () {
    Schema::create('lock_test_cache', function (Blueprint $table) {
        $table->string('key')->primary();
        $table->mediumText('value');
        $table->integer('expiration');
    });
    Schema::create('lock_test_cache_locks', function (Blueprint $table) {
        $table->string('key')->primary();
        $table->string('owner');
        $table->integer('expiration');
    });
    config(['cache.default' => 'lock-db', 'cache.stores.lock-db' => [
        'driver' => 'database', 'table' => 'lock_test_cache', 'lock_table' => 'lock_test_cache_locks',
    ]]);

    try {
        expectExclusive();
    } finally {
        Schema::dropIfExists('lock_test_cache');
        Schema::dropIfExists('lock_test_cache_locks');
    }
});

it('holds a mailbox when the store reports an unchanged write as failed', function () {
    lockStore(new UnchangedWriteStore);

    expectExclusive();
});

it('holds a mailbox in a store without locks', function () {
    lockStore(new LocklessStore);

    expectExclusive();
});

it('gives way when another process wrote last in a store without locks', function () {
    lockStore(new LocklessStore)->writtenByOther = 'other';

    expect((new MailboxLock(['a']))->acquire())->toBeFalse();
});

it('reports a cache store that does not keep the hold', function () {
    lockStore(new ForgetfulStore);

    expect(fn () => (new MailboxLock(['a']))->acquire())->toThrow(RuntimeException::class, 'cache store');
});
