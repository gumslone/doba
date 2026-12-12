<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasMedia;
use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

/**
 * The sellable unit — a room *category*, not a physical room.
 *
 * Money is integer minor units (§5): default_rate 12500 is €125.00.
 *
 * @property int $id
 * @property string $code
 * @property string $kind
 * @property int|null $bedrooms
 * @property int|null $bathrooms
 * @property int $cleaning_fee
 * @property int $min_nights
 * @property int $base_occupancy
 * @property int $max_occupancy
 * @property int|null $default_rate
 * @property string|null $ical_token
 */
class RoomType extends Model implements HasMedia
{
    use HasTranslations;

    /** A hotel room: sold per night, serviced daily. */
    public const ROOM = 'room';

    /** A self-catering unit: bedrooms, a kitchen, a cleaning fee, a minimum stay. */
    public const APARTMENT = 'apartment';

    public const KINDS = [self::ROOM, self::APARTMENT];

    protected string $translationModel = RoomTypeTranslation::class;

    protected string $translationForeignKey = 'room_type_id';

    protected $fillable = [
        'code', 'kind', 'base_occupancy', 'max_occupancy', 'max_adults', 'max_children',
        'extra_adult_price', 'extra_child_price', 'size_sqm', 'bed_setup', 'bedrooms', 'bathrooms',
        'default_rate', 'cleaning_fee', 'min_nights', 'total_units', 'sort_order', 'is_active',
    ];

    /**
     * Deliberately absent from $fillable: the calendar token is the only
     * credential on the export URL, so it is generated here and can never
     * arrive from a request.
     */
    protected static function booted(): void
    {
        static::creating(static function (self $roomType): void {
            $roomType->ical_token ??= Str::random(40);
        });
    }

    /**
     * The subscribable calendar URL handed to Booking.com or Airbnb.
     */
    public function icalUrl(): ?string
    {
        return $this->ical_token === null
            ? null
            : url("/ical/{$this->id}/{$this->ical_token}.ics");
    }

    public function isApartment(): bool
    {
        return $this->kind === self::APARTMENT;
    }

    /**
     * The shortest stay this type sells at all, never below one night.
     */
    public function minNights(): int
    {
        return max(1, (int) $this->min_nights);
    }

    protected $casts = [
        'base_occupancy' => 'integer',
        'max_occupancy' => 'integer',
        'max_adults' => 'integer',
        'max_children' => 'integer',
        'extra_adult_price' => 'integer',
        'extra_child_price' => 'integer',
        'size_sqm' => 'integer',
        'bedrooms' => 'integer',
        'bathrooms' => 'integer',
        'default_rate' => 'integer',
        'cleaning_fee' => 'integer',
        'min_nights' => 'integer',
        'total_units' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * The physical doors of this category, where the hotel lists them.
     *
     * @return HasMany<Room, $this>
     */
    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    /**
     * @return MorphMany<Media, $this>
     */
    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable')->orderBy('sort_order');
    }

    /**
     * @return BelongsToMany<Amenity, $this>
     */
    public function amenities(): BelongsToMany
    {
        return $this->belongsToMany(Amenity::class)->orderBy('sort_order');
    }

    /**
     * Amenity names in the current locale — the shape both the Blade list
     * and the JSON-LD amenityFeature entries consume.
     *
     * @return array<int,string>
     */
    public function amenityNames(): array
    {
        return $this->amenities
            ->map(static fn (Amenity $amenity): ?string => $amenity->t('name'))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * What the room includes, grouped for the guest: bed, bathroom,
     * comfort, view. Categories keep their declared order and empty ones
     * disappear.
     *
     * @return array<string,array<int,Amenity>>
     */
    public function inclusionsByCategory(): array
    {
        $grouped = $this->amenities->groupBy('category');
        $ordered = [];

        foreach (Amenity::CATEGORIES as $category) {
            if ($grouped->has($category)) {
                $ordered[$category] = $grouped->get($category)->all();
            }
        }

        // Anything using a category the constant does not know still shows,
        // rather than silently vanishing from the room page.
        foreach ($grouped as $category => $amenities) {
            if (! isset($ordered[$category])) {
                $ordered[$category] = $amenities->all();
            }
        }

        return $ordered;
    }

    /**
     * @return Collection<int,Extra>
     */
    public function availableExtras(): Collection
    {
        return Extra::query()
            ->active()
            ->forRoomType($this)
            ->with('translations')
            ->get();
    }

    /**
     * @param  Builder<RoomType>  $query
     * @return Builder<RoomType>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param  Builder<RoomType>  $query
     * @return Builder<RoomType>
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Resolve by the slug of a given locale.
     *
     * Scoped to the locale, not to any locale, so /en/rooms/doppelzimmer is a
     * 404 rather than a second URL for a page that already exists at
     * /de/zimmer/doppelzimmer.
     */
    public static function findBySlug(string $slug, string $locale): ?static
    {
        return static::query()
            ->active()
            ->whereHas('translations', static fn (Builder $q) => $q
                ->where('locale', $locale)
                ->where('slug', $slug))
            ->with(['translations', 'media', 'amenities.translations'])
            ->first();
    }

    public function coverImage(): ?Media
    {
        return $this->media->firstWhere('is_cover', true) ?? $this->media->first();
    }

    /**
     * What a party larger than the room's base occupancy pays on top, per
     * unit per night (§7).
     *
     * A double sold for two that also sleeps a third on the sofa bed: the
     * third person is the surcharge. Adults fill the base places first;
     * children pay the child price only for places beyond it. The prices
     * were editable in the admin and printed on the room page for a long
     * time without ever being added to anything.
     */
    public function occupancySurcharge(int $adults, int $children): int
    {
        $base = max(1, (int) $this->base_occupancy);
        $extraAdults = max(0, $adults - $base);
        $extraChildren = max(0, $children - max(0, $base - $adults));

        return $extraAdults * max(0, (int) $this->extra_adult_price)
            + $extraChildren * max(0, (int) $this->extra_child_price);
    }

    /**
     * How a party is spread over several units of this type, as the
     * booking stores it: the fuller rooms first.
     *
     * @return array{0:int,1:int} adults and children in one unit
     */
    public static function partyPerUnit(int $adults, int $children, int $units): array
    {
        $units = max(1, $units);

        return [(int) ceil($adults / $units), (int) floor($children / $units)];
    }
}
