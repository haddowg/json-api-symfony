<?php

declare(strict_types=1);

namespace haddowg\JsonApiBundle\Tests\Functional\App\CursorTimes;

use Doctrine\ORM\Mapping as ORM;

/**
 * One nullable column of each date and time type Doctrine registers, all set from one
 * instant.
 */
trait HoldsTimes
{
    /**
     * Each property.
     */
    public const array TIMES = ['date', 'dateImmutable', 'datetime', 'datetimeImmutable', 'datetimetz', 'datetimetzImmutable', 'time', 'timeImmutable', 'dateinterval'];

    #[ORM\Column(name: 'at_date', type: 'date', nullable: true)]
    public ?\DateTime $date = null;

    #[ORM\Column(name: 'at_date_immutable', type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $dateImmutable = null;

    #[ORM\Column(name: 'at_datetime', type: 'datetime', nullable: true)]
    public ?\DateTime $datetime = null;

    #[ORM\Column(name: 'at_datetime_immutable', type: 'datetime_immutable', nullable: true)]
    public ?\DateTimeImmutable $datetimeImmutable = null;

    #[ORM\Column(name: 'at_datetimetz', type: 'datetimetz', nullable: true)]
    public ?\DateTime $datetimetz = null;

    #[ORM\Column(name: 'at_datetimetz_immutable', type: 'datetimetz_immutable', nullable: true)]
    public ?\DateTimeImmutable $datetimetzImmutable = null;

    #[ORM\Column(name: 'at_time', type: 'time', nullable: true)]
    public ?\DateTime $time = null;

    #[ORM\Column(name: 'at_time_immutable', type: 'time_immutable', nullable: true)]
    public ?\DateTimeImmutable $timeImmutable = null;

    #[ORM\Column(name: 'at_dateinterval', type: 'dateinterval', nullable: true)]
    public ?\DateInterval $dateinterval = null;

    private function setTimes(?string $at): void
    {
        if ($at === null) {
            return;
        }

        $this->date = new \DateTime($at);
        $this->dateImmutable = new \DateTimeImmutable($at);
        $this->datetime = new \DateTime($at);
        $this->datetimeImmutable = new \DateTimeImmutable($at);
        $this->datetimetz = new \DateTime($at);
        $this->datetimetzImmutable = new \DateTimeImmutable($at);
        $this->time = new \DateTime($at);
        $this->timeImmutable = new \DateTimeImmutable($at);
        $this->dateinterval = (new \DateTimeImmutable('2026-01-01 00:00:00'))->diff($this->datetimeImmutable);
    }
}
