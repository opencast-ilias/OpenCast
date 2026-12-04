<?php

declare(strict_types=1);

namespace srag\Plugins\Opencast\UI\Integration;

use srag\Plugins\Opencast\Model\Event\Event;
use srag\Plugins\Opencast\Container\Container;

/**
 * @author Fabian Schmid <fabian@sr.solutions>
 * @internal
 */
trait Commons
{
    private array $series_name_cache = [];

    protected function getSeriesName(Event $event): string
    {
        $series_id = $event->getSeries();
        if (isset($this->series_name_cache[$series_id])) {
            return $this->series_name_cache[$series_id];
        }

        $series_name = $this->series_repository->find($series_id)->getMetadata()->getField('title')->getValue();

        return $this->series_name_cache[$series_id] = $series_name;
    }

    /**
     * @throws \LogicException if the using class does not have a container property.
     */
    private function translate(string $key): string
    {
        if (!isset($this->container) || !$this->container instanceof Container) {
            throw new \LogicException(
                "The using class must have a 'container' property of" . Container::class . " type."
            );
        }
        return $this->container->translator()->translate($key);
    }

    /**
     * "31. Dec 2026, 13:00" in the language, timezone and time format of the current user.
     */
    public function formatDate(string|\DateTimeInterface $date): string
    {
        if (is_string($date)) {
            $date = new \DateTimeImmutable($date);
        }
        return $this->withAbsoluteDates(
            fn(): string => \ilDatePresentation::formatDate($this->toIlDateTime($date))
        );
    }

    /**
     * "31. Dec 2026, 13:00 - 14:00" (or both dates if the period spans several days) in the language,
     * timezone and time format of the current user. See #588.
     */
    public function formatPeriod(\DateTimeInterface $start, \DateTimeInterface $end): string
    {
        return $this->withAbsoluteDates(
            fn(): string => \ilDatePresentation::formatPeriod($this->toIlDateTime($start), $this->toIlDateTime($end))
        );
    }

    /**
     * "13:00" (or "1:00pm") in the timezone and time format of the current user.
     */
    public function formatTime(\DateTimeInterface $date): string
    {
        return \ilDatePresentation::formatDate($this->toIlDateTime($date), true);
    }

    private function toIlDateTime(\DateTimeInterface $date): \ilDateTime
    {
        return new \ilDateTime($date->getTimestamp(), IL_CAL_UNIX);
    }

    /**
     * Event dates are always shown as dates, never as "Today" or "Tomorrow".
     */
    private function withAbsoluteDates(callable $format): string
    {
        $use_relative_dates = \ilDatePresentation::useRelativeDates();
        \ilDatePresentation::setUseRelativeDates(false);
        try {
            return $format();
        } finally {
            \ilDatePresentation::setUseRelativeDates($use_relative_dates);
        }
    }

    /**
     * The timezone the current user expects dates to be displayed in. Opencast delivers timestamps in
     * UTC, so they must be converted before display (otherwise scheduled events show the UTC time). See #499.
     */
    public function userTimeZone(): \DateTimeZone
    {
        if (!isset($this->container) || !$this->container instanceof Container) {
            return new \DateTimeZone('UTC');
        }
        try {
            return new \DateTimeZone($this->container->ilias()->user()->getTimeZone() ?: 'UTC');
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

}
