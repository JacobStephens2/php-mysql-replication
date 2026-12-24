<?php

declare(strict_types=1);

namespace MySQLReplication\Gtid;

final class MariaDbPosition
{
    private array $domains = [];

    public function __construct(string $positions)
    {
        foreach (explode(',', $positions) as $position) {
            $parts = explode('-', trim($position));
            // A legacy sequence alone has no domain to resume.
            if (count($parts) !== 3) {
                continue;
            }
            [$domain, $server, $sequence] = $parts;
            $this->advance((int)$domain, (int)$server, $sequence);
        }
    }

    public function __toString(): string
    {
        $positions = [];
        foreach ($this->domains as $domain => [$server, $sequence]) {
            $positions[] = $domain . '-' . $server . '-' . $sequence;
        }

        return implode(',', $positions);
    }

    public function advance(int $domain, int $server, string $sequence): void
    {
        if (!isset($this->domains[$domain]) || bccomp($sequence, $this->domains[$domain][1], 0) > 0) {
            $this->domains[$domain] = [$server, $sequence];
        }
    }
}
