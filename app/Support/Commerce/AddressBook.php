<?php

namespace App\Support\Commerce;

use App\Models\Address;
use App\Models\User;
use App\Support\Ownership;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A customer's saved addresses. Addresses are owned through
 * {@see Ownership}, not a user id, so a team can have an address book in 1.1.
 */
class AddressBook
{
    /**
     * @return Collection<int, Address>
     */
    public function for(User $user): Collection
    {
        return Address::query()
            ->visibleTo($user)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();
    }

    /**
     * The most addresses one book holds (`COMMERCE_ADDRESSES_MAX`, 20 by default).
     */
    public function limit(): int
    {
        return max(1, (int) config('commerce.addresses.max', 20));
    }

    /**
     * Whether a new address of this customer's would be refused. For the page: {@see create()} decides again under a lock.
     */
    public function isFull(User $user): bool
    {
        return Address::query()->ownedBy(Ownership::newRecordOwnerFor($user))->count() >= $this->limit();
    }

    /**
     * Save an address, unless the customer already has exactly that one. The
     * first address saved becomes the default. Null when the book is full: the
     * order goes ahead with its own copy, and nothing is saved.
     */
    public function remember(User $user, AddressData $data): ?Address
    {
        $owner = Ownership::newRecordOwnerFor($user);

        $existing = Address::query()->ownedBy($owner)->get()->first(
            fn (Address $address) => AddressData::fromModel($address)->toArray() === $data->toArray(),
        );

        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->create($user, $data->toArray(), makeDefault: ! Address::query()->ownedBy($owner)->exists());
        } catch (AddressBookFull) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     *
     * @throws AddressBookFull When the customer already has as many addresses as the book holds.
     */
    public function create(User $user, array $attributes, bool $makeDefault = false): Address
    {
        $max = $this->limit();

        return DB::transaction(function () use ($user, $attributes, $makeDefault, $max) {
            $owner = Ownership::newRecordOwnerFor($user);

            // One new address at a time, or two requests could both count 19 and both save (21). What is locked is the member's own
            // row, which always exists: locking the range of their addresses instead would, on an empty book, let both requests lock
            // the same gap and deadlock (the same as the wishlist, Wishlists::add()). In 1.0 the member is the book's owner. A team's
            // book (1.1, docs/ownership.md) is shared by several members, and then the team's row is the one to lock.
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            // A locking read, so it sees what another request committed while this one waited (not a snapshot from before), and
            // ids rather than count(*): PostgreSQL refuses FOR UPDATE with an aggregate.
            if (count(Address::query()->ownedBy($owner)->lockForUpdate()->pluck('id')->all()) >= $max) {
                throw new AddressBookFull($max);
            }

            $address = new Address($attributes);
            $address->assignOwner($owner);
            $address->is_default = false;
            $address->save();

            if ($makeDefault || ($attributes['is_default'] ?? false)) {
                $this->makeDefault($address);
            }

            return $address;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Address $address, array $attributes): Address
    {
        return DB::transaction(function () use ($address, $attributes) {
            $wantsDefault = (bool) ($attributes['is_default'] ?? false);
            unset($attributes['is_default']);

            $address->fill($attributes)->save();

            if ($wantsDefault) {
                $this->makeDefault($address);
            }

            return $address->refresh();
        });
    }

    public function makeDefault(Address $address): void
    {
        DB::transaction(function () use ($address) {
            Address::query()
                ->where('owner_type', $address->owner_type)
                ->where('owner_id', $address->owner_id)
                ->update(['is_default' => false]);

            $address->forceFill(['is_default' => true])->save();
        });
    }

    /**
     * Delete an address. If it was the default, the oldest remaining one takes over.
     */
    public function delete(Address $address): void
    {
        DB::transaction(function () use ($address) {
            $wasDefault = $address->is_default;
            $address->delete();

            if ($wasDefault) {
                Address::query()
                    ->where('owner_type', $address->owner_type)
                    ->where('owner_id', $address->owner_id)
                    ->orderBy('id')
                    ->first()
                    ?->forceFill(['is_default' => true])
                    ->save();
            }
        });
    }
}
