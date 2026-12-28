<?php

declare(strict_types=1);

namespace App\Dev\Clock;

use Symfony\Component\Clock\ClockInterface;

/**
 * Dev-only clock that can be frozen at an arbitrary point in time.
 *
 * When var/simulated_clock contains a UTC datetime ("Y-m-d H:i:s"), now()
 * returns that moment instead of the real time. When the file is absent,
 * behaves exactly like the native clock.
 *
 * The file is managed by the app:dev:clock command. This service is wired
 * as the ClockInterface implementation only in the dev environment
 * (see config/services.yaml, when@dev) – production always uses the
 * native clock.
 */
class SimulatedClock implements ClockInterface
{
    private const CLOCK_FILE = 'simulated_clock';

    private \DateTimeZone $timezone;

    public function __construct(
        private string $projectDir,
        \DateTimeZone|string|null $timezone = null,
    ) {
        $this->timezone = \is_string($timezone)
            ? new \DateTimeZone($timezone)
            : ($timezone ?? new \DateTimeZone('UTC'));
    }

    /** The simulated time when the clock is frozen, otherwise the real time. */
    public function now(): \DateTimeImmutable
    {
        $simulated = $this->readSimulatedTime();

        if ($simulated !== null) {
            return $simulated->setTimezone($this->timezone);
        }

        return new \DateTimeImmutable('now', $this->timezone);
    }

    /** Sleeps for the given seconds; a no-op while the clock is frozen. */
    public function sleep(float|int $seconds): void
    {
        // When time is frozen, sleeping has no observable effect on now().
        if ($this->readSimulatedTime() !== null) {
            return;
        }

        if ($seconds > 0) {
            usleep((int) ($seconds * 1_000_000));
        }
    }

    /** Returns a copy of this clock bound to the given timezone. */
    public function withTimeZone(\DateTimeZone|string $timezone): static
    {
        $clone = clone $this;
        $clone->timezone = \is_string($timezone) ? new \DateTimeZone($timezone) : $timezone;

        return $clone;
    }

    /**
     * Whether the clock is currently frozen at a simulated time.
     */
    public function isSimulated(): bool
    {
        return $this->readSimulatedTime() !== null;
    }

    /**
     * Freeze the clock at the given UTC moment.
     */
    public function setSimulatedTime(\DateTimeImmutable $time): void
    {
        file_put_contents(
            $this->getClockFilePath(),
            $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            LOCK_EX,
        );
    }

    /**
     * Remove the simulated time and return to the native clock.
     */
    public function reset(): void
    {
        $path = $this->getClockFilePath();

        if (file_exists($path)) {
            unlink($path);
        }
    }

    /** Absolute path to the file that holds the frozen simulated time. */
    public function getClockFilePath(): string
    {
        return $this->projectDir . '/var/' . self::CLOCK_FILE;
    }

    private function readSimulatedTime(): ?\DateTimeImmutable
    {
        $path = $this->getClockFilePath();

        if (!is_file($path)) {
            return null;
        }

        $raw = trim((string) @file_get_contents($path));

        if ($raw === '') {
            return null;
        }

        $time = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, new \DateTimeZone('UTC'));

        return $time === false ? null : $time;
    }
}
