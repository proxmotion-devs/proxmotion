<?php

declare(strict_types=1);

namespace App\Domain\Backups;

use App\Proxmox\Data\BackupJobConfig;

/**
 * The command a vzdump task began with. Proxmox writes no job ID into a task, but its
 * log repeats the options of the job that started it (docs/adr/0111 §2).
 */
final readonly class BackupJobCommand
{
    /** Options of a job that Proxmox leaves out of the command or that say nothing about it. */
    private const array NOT_IN_COMMAND = ['id', 'vmid', 'type', 'enabled', 'schedule', 'comment', 'next-run', 'repeat-missed', 'starttime', 'dow', 'quiet', 'mailto', 'digest'];

    /**
     * @param  list<string>  $guests
     * @param  array<string, string>  $options
     */
    private function __construct(public array $guests, public array $options) {}

    public static function parse(string $command): ?self
    {
        $words = self::words($command);
        if (array_shift($words) !== 'vzdump') {
            return null;
        }

        $guests = [];
        while ($words !== [] && ctype_digit($words[0])) {
            $guests[] = array_shift($words);
        }

        $options = [];
        while ($words !== []) {
            $name = array_shift($words);
            if (! str_starts_with($name, '--') || $words === []) {
                return null;
            }
            $options[substr($name, 2)] = array_shift($words);
        }
        sort($guests);

        return new self($guests, $options);
    }

    /** Jobs run quietly; a backup started by hand does not. */
    public function isScheduled(): bool
    {
        return ($this->options['quiet'] ?? '0') === '1';
    }

    /**
     * How many options differ from the job's, or null when it cannot be a run of it:
     * the guests, the storage and the mode always agree.
     */
    public function differences(BackupJobConfig $job): ?int
    {
        $guests = preg_split('/[\s,;]+/', $job->options['vmid'] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($guests);
        if ($guests !== $this->guests || ($job->options['mode'] ?? 'snapshot') !== ($this->options['mode'] ?? 'snapshot')) {
            return null;
        }
        foreach (['pool', 'storage', 'all', 'node'] as $option) {
            if (($job->options[$option] ?? '') !== ($this->options[$option] ?? '') && ! ($option === 'all' && ($job->options[$option] ?? '0') === ($this->options[$option] ?? '0'))) {
                return null;
            }
        }

        $wanted = array_diff_key($job->options, array_flip(self::NOT_IN_COMMAND));
        $given = array_diff_key($this->options, array_flip(self::NOT_IN_COMMAND));

        return count(array_diff_assoc($wanted, $given)) + count(array_diff_key($given, $wanted));
    }

    /**
     * The words of a line quoted for a shell: '…', with \ outside the quotes.
     *
     * @return list<string>
     */
    private static function words(string $line): array
    {
        $words = [];
        $word = null;
        $quote = null;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];
            if ($quote !== null) {
                if ($char === $quote) {
                    $quote = null;
                } elseif ($quote === '"' && $char === '\\' && $i + 1 < $length) {
                    $word .= $line[++$i];
                } else {
                    $word .= $char;
                }
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
                $word ??= '';
            } elseif ($char === '\\' && $i + 1 < $length) {
                $word .= $line[++$i];
            } elseif ($char === ' ') {
                if ($word !== null) {
                    $words[] = $word;
                    $word = null;
                }
            } else {
                $word .= $char;
            }
        }
        if ($word !== null) {
            $words[] = $word;
        }

        return $words;
    }
}
