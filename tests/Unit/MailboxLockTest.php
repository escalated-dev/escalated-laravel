<?php

use Escalated\Laravel\Mail\MailboxLock;
use Illuminate\Cache\ArrayLock;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

/** Reports a write that changed nothing as failed, as the database store does on MySQL. */
class UnchangedWriteStore extends ArrayStore
{
    public function put($key, $value, $seconds)
    {
        $same = $this->get($key) === $value;

        return parent::put($key, $value, $seconds) && ! $same;
    }
}

/** A store that can start to drop writes, answer with an old value, or keep its lock taken. */
class FaultyStore extends ArrayStore
{
    public bool $dropsWrites = false;

    public bool $lockTaken = false;

    public mixed $staleValue = null;

    public function get($key)
    {
        return $this->staleValue ?? parent::get($key);
    }

    public function put($key, $value, $seconds)
    {
        return ! $this->dropsWrites && parent::put($key, $value, $seconds);
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        return new class($this, $name, $seconds, $owner) extends ArrayLock
        {
            public function acquire()
            {
                return ! $this->store->lockTaken && parent::acquire();
            }
        };
    }
}

/** A store without locks. */
class LocklessStore implements Store
{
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
        return $this->store->put($key, $value, $seconds);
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

it('loses the mailbox when the renewal is not stored', function () {
    $store = lockStore(new FaultyStore);
    $lock = new MailboxLock(['a']);
    expect($lock->acquire())->toBeTrue()->and($lock->renew())->toBeTrue();

    $store->dropsWrites = true;

    expect($lock->renew())->toBeFalse();
});

it('does not renew a mailbox while the guarding lock is not free', function () {
    Sleep::fake(syncWithCarbon: true);
    Log::spy();
    $store = lockStore(new FaultyStore);
    $holder = new MailboxLock(['a']);
    expect($holder->acquire())->toBeTrue();

    $store->lockTaken = true;

    expect($holder->renew())->toBeFalse()->and((new MailboxLock(['a']))->acquire())->toBeFalse();
    Log::shouldHaveReceived('warning')->twice();
    expect(fn () => (new MailboxLock(['b']))->acquire())->toThrow(RuntimeException::class, 'cache store');
});

it('fails to take a mailbox that nobody holds when the store does not keep the hold', function () {
    lockStore(new FaultyStore)->dropsWrites = true;

    expect(fn () => (new MailboxLock(['a']))->acquire())->toThrow(RuntimeException::class, 'cache store');
});

it('renews when the store answers with an earlier value of the same run', function () {
    $store = lockStore(new FaultyStore);
    $key = 'escalated:imap-poll:'.hash('sha256', '["a"]');
    $lock = new MailboxLock(['a']);
    $lock->acquire();
    $first = $store->get($key);
    $lock->renew();
    expect($store->get($key))->not->toBe($first);

    $store->staleValue = $first;

    expect($lock->renew())->toBeTrue()->and((new MailboxLock(['a']))->renew())->toBeFalse();
});

it('takes a mailbox without reading the hold back', function () {
    // An eventually consistent store may not show the write yet.
    $store = lockStore(new class extends ArrayStore
    {
        public function get($key)
        {
            return null;
        }
    });

    expect((new MailboxLock(['a']))->acquire())->toBeTrue();
});

it('finds a mailbox busy when its holder lets go right after', function () {
    $store = lockStore(new class extends ArrayStore
    {
        public bool $letsGo = false;

        public function lock($name, $seconds = 0, $owner = null)
        {
            return new class($this, $name, $seconds, $owner) extends ArrayLock
            {
                public function release()
                {
                    // The next to take the guard is the holder, giving up the mailbox.
                    if ($this->store->letsGo) {
                        $this->store->forget('escalated:imap-poll:'.hash('sha256', '["a"]'));
                    }

                    return parent::release();
                }
            };
        }
    });
    expect((new MailboxLock(['a']))->acquire())->toBeTrue();
    $store->letsGo = true;

    expect((new MailboxLock(['a']))->acquire())->toBeFalse();
});
