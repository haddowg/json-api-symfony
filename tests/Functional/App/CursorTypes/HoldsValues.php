<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTypes;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * One nullable column of each type whose PHP value isn't what its column holds, all set from
 * one number.
 */
trait HoldsValues
{
    /**
     * Each property.
     */
    public const array VALUES = ['rank', 'number', 'candidate', 'secret', 'sealed', 'raw', 'grade', 'price', 'moment', 'meta', 'tags', 'datePoint', 'dayPoint', 'timePoint', 'uuid', 'ulid', 'plays', 'streams', 'gain', 'fee', 'live', 'released', 'title'];

    #[ORM\Column(name: 'v_cy_rank', type: 'cy_rank', nullable: true)]
    public ?CyRank $rank = null;

    #[ORM\Column(name: 'v_cy_number', type: 'cy_number', nullable: true)]
    public ?CyNumber $number = null;

    #[ORM\Column(name: 'v_cy_candidate', type: 'cy_candidate', nullable: true)]
    public ?CyNumber $candidate = null;

    #[ORM\Column(name: 'v_cy_secret', type: 'cy_secret', length: 255, nullable: true)]
    public ?string $secret = null;

    #[ORM\Column(name: 'v_cy_sealed', type: 'cy_sealed', length: 255, nullable: true)]
    public ?string $sealed = null;

    /** @var string|resource|null */
    #[ORM\Column(name: 'v_binary', type: 'binary', length: 16, nullable: true)]
    public mixed $raw = null;

    #[ORM\Column(name: 'v_cy_grade', type: 'cy_grade', nullable: true)]
    public ?CyGrade $grade = null;

    #[ORM\Column(name: 'v_cy_price', type: 'cy_price', nullable: true)]
    public ?float $price = null;

    #[ORM\Column(name: 'v_cy_moment', type: 'cy_moment', nullable: true)]
    public ?\DateTimeImmutable $moment = null;

    /** @var array<array-key, mixed>|null */
    #[ORM\Column(name: 'v_json', type: 'json', nullable: true)]
    public ?array $meta = null;

    /** @var array<array-key, mixed>|null */
    #[ORM\Column(name: 'v_simple_array', type: 'simple_array', nullable: true)]
    public ?array $tags = null;

    #[ORM\Column(name: 'v_date_point', type: 'date_point', nullable: true)]
    public ?\DateTimeImmutable $datePoint = null;

    #[ORM\Column(name: 'v_day_point', type: 'day_point', nullable: true)]
    public ?\DateTimeImmutable $dayPoint = null;

    #[ORM\Column(name: 'v_time_point', type: 'time_point', nullable: true)]
    public ?\DateTimeImmutable $timePoint = null;

    #[ORM\Column(name: 'v_uuid', type: 'uuid', nullable: true)]
    public ?Uuid $uuid = null;

    #[ORM\Column(name: 'v_ulid', type: 'ulid', nullable: true)]
    public ?Ulid $ulid = null;

    #[ORM\Column(name: 'v_integer', type: 'integer', nullable: true)]
    public ?int $plays = null;

    #[ORM\Column(name: 'v_bigint', type: 'bigint', nullable: true)]
    public int|string|null $streams = null;

    #[ORM\Column(name: 'v_float', type: 'float', nullable: true)]
    public ?float $gain = null;

    #[ORM\Column(name: 'v_decimal', type: 'decimal', precision: 8, scale: 2, nullable: true)]
    public ?string $fee = null;

    #[ORM\Column(name: 'v_boolean', type: 'boolean', nullable: true)]
    public ?bool $live = null;

    #[ORM\Column(name: 'v_date', type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $released = null;

    #[ORM\Column(name: 'v_string', type: 'string', length: 255, nullable: true)]
    public ?string $title = null;

    private function setValues(?int $value): void
    {
        if ($value === null) {
            return;
        }

        $this->rank = new CyRank($value);
        $this->number = new CyNumber($value);
        $this->candidate = new CyNumber($value);
        $this->secret = 'secret ' . $value;
        $this->sealed = 'sealed ' . $value;
        $this->raw = \pack('N', $value + 0xF0000000);
        $this->grade = [CyGrade::Low, CyGrade::Mid, CyGrade::High][$value % 3];
        $this->price = $value / 100;
        $this->moment = new \DateTimeImmutable('2026-03-01 09:00:00 +' . $value . ' seconds');
        $this->meta = ['rank' => $value];
        $this->tags = ['tag', (string) $value];
        $this->datePoint = new \DateTimeImmutable('2026-03-01 09:00:00 +' . $value . ' seconds');
        $this->dayPoint = new \DateTimeImmutable('2026-03-01 +' . $value . ' days');
        $this->timePoint = $this->datePoint;
        $this->uuid = Uuid::fromString(\sprintf('0190b6a0-7a3c-7def-8a11-%012d', $value));
        $this->ulid = Ulid::fromString($this->uuid->toBase32());
        $this->plays = $value * 7;
        $this->streams = $value * 5_000_000_000;
        $this->gain = $value / 8;
        $this->fee = \number_format($value * 1.1, 2, '.', '');
        $this->live = $value > 50;
        $this->released = $this->dayPoint;
        $this->title = 'Track ' . $value;
    }
}
