<?php

declare(strict_types=1);

namespace Thallo\Tenancy\ApiKeyBinding;

use Glueful\Auth\ApiKey\ApiKey;
use Glueful\Auth\ApiKey\ApiKeyService;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;

/**
 * Moves API keys between {@see PendingApiKeyBindings} (the record) and the framework binding on
 * `api_keys`, the only binding a request is checked against.
 *
 * These are trusted platform transitions, not the framework's create path, so they write the
 * binding columns directly, under four rules: only a recorded key is ever bound (a key someone
 * left unbound stays unbound); an existing binding is never overwritten (a disagreeing one is
 * reported and its record kept); a revoked or missing key is never bound (its record is dropped);
 * and nobody is made a member of anything (a bound key whose owner is not a member of its
 * workspace is refused at login, as any bound key is).
 */
final class ApiKeyBindingTransition
{
    public const TYPE = 'tenant';

    public function __construct(
        private readonly ApplicationContext $context,
        private readonly Connection $connection,
        private readonly PendingApiKeyBindings $pending,
    ) {
    }

    /**
     * Turning workspaces on: bind each recorded key waiting for the single store's workspace,
     * which is becoming the default workspace. A record for any other workspace is left alone
     * (the single-store conversion only speaks for the single store).
     *
     * @return array{bound: list<string>, skipped: array<string, string>} key uuid => reason
     */
    public function adopt(string $defaultTenantUuid): array
    {
        $bound = [];
        $skipped = [];
        foreach ($this->pending->all() as $keyUuid => $tenantUuid) {
            if ($tenantUuid !== $defaultTenantUuid) {
                $skipped[$keyUuid] = 'recorded for another workspace';
                continue;
            }
            $outcome = $this->bindRecorded($keyUuid, $tenantUuid);
            if ($outcome === 'bound') {
                $bound[] = $keyUuid;
            } elseif ($outcome !== 'done') {
                $skipped[$keyUuid] = $outcome;
            }
        }

        return ['bound' => $bound, 'skipped' => $skipped];
    }

    /**
     * Turning workspaces off (only one workspace is left, the default): the framework refuses a
     * bound key while workspaces are not enforced, so each live key bound to the default
     * workspace goes back into the record and loses its binding. Turning workspaces on again
     * binds the same keys. Returns how many keys were released.
     */
    public function release(string $defaultTenantUuid): int
    {
        $rows = $this->connection->table('api_keys')
            ->where('binding_type', self::TYPE)
            ->where('binding_id', $defaultTenantUuid)
            ->whereNull('revoked_at')
            ->get();
        foreach ($rows as $row) {
            $this->pending->record((string) $row['uuid'], $defaultTenantUuid);
        }
        $this->connection->table('api_keys')
            ->where('binding_type', self::TYPE)
            ->where('binding_id', $defaultTenantUuid)
            ->whereNull('revoked_at')
            ->update(['binding_type' => null, 'binding_id' => null]);

        return count($rows);
    }

    /**
     * A site with workspaces on whose keys were bound in the record only (before this release):
     * copy each record onto its key, re-read the key, and drop the record only once the key
     * carries it. Restartable: a key already bound the same way just loses its record.
     *
     * @return array{copied: list<string>, dropped: list<string>, kept: array<string, string>}
     */
    public function copyRecorded(): array
    {
        $copied = [];
        $dropped = [];
        $kept = [];
        foreach ($this->pending->all() as $keyUuid => $tenantUuid) {
            if (!$this->workspaceExists($tenantUuid)) {
                // Left refused (pending) rather than guessed at: the workspace it was bound to is gone.
                $kept[$keyUuid] = 'its workspace no longer exists';
                continue;
            }
            $outcome = $this->bindRecorded($keyUuid, $tenantUuid);
            match ($outcome) {
                'bound' => $copied[] = $keyUuid,
                'done', 'revoked', 'missing' => $dropped[] = $keyUuid,
                default => $kept[$keyUuid] = $outcome,
            };
        }

        return ['copied' => $copied, 'dropped' => $dropped, 'kept' => $kept];
    }

    /**
     * Deleting a workspace: revoke every live key bound to it (rotated ones included) and drop
     * the records waiting for it. Unbinding instead would leave working keys behind.
     */
    public function revokeFor(string $tenantUuid): int
    {
        $revoked = 0;
        $keys = ApiKey::query($this->context)
            ->where('binding_type', self::TYPE)
            ->where('binding_id', $tenantUuid)
            ->whereNull('revoked_at')
            ->get();
        foreach ($keys as $key) {
            if ($key instanceof ApiKey) {
                ApiKeyService::revoke($this->context, $key);
                $revoked++;
            }
        }
        foreach ($this->pending->keysFor($tenantUuid) as $keyUuid) {
            $this->pending->forget($keyUuid);
        }

        return $revoked;
    }

    /** No live key is bound to $tenantUuid and none waits for it. */
    public function noneLeftFor(string $tenantUuid): bool
    {
        $live = $this->connection->table('api_keys')
            ->where('binding_type', self::TYPE)
            ->where('binding_id', $tenantUuid)
            ->whereNull('revoked_at')
            ->count();

        return $live === 0 && $this->pending->keysFor($tenantUuid) === [];
    }

    /**
     * Bind one recorded key to its recorded workspace, verified by re-reading it.
     *
     * @return string 'bound' (now bound, record dropped), 'done' (already bound so, record
     *                dropped), 'revoked' / 'missing' (record dropped, nothing bound), or a
     *                reason the record was kept
     */
    private function bindRecorded(string $keyUuid, string $tenantUuid): string
    {
        $key = $this->keyRow($keyUuid);
        if ($key === null) {
            $this->pending->forget($keyUuid);

            return 'missing';
        }
        if (($key['revoked_at'] ?? null) !== null) {
            $this->pending->forget($keyUuid);

            return 'revoked';
        }
        if (($key['binding_type'] ?? null) !== null) {
            if ($key['binding_type'] === self::TYPE && (string) $key['binding_id'] === $tenantUuid) {
                $this->pending->forget($keyUuid);

                return 'done';
            }

            return 'already bound to ' . $key['binding_type'] . ':' . $key['binding_id'];
        }

        $this->connection->table('api_keys')
            ->where('uuid', $keyUuid)
            ->whereNull('binding_type')
            ->whereNull('revoked_at')
            ->update(['binding_type' => self::TYPE, 'binding_id' => $tenantUuid]);

        $after = $this->keyRow($keyUuid);
        if (
            $after === null
            || ($after['binding_type'] ?? null) !== self::TYPE
            || (string) ($after['binding_id'] ?? '') !== $tenantUuid
        ) {
            return 'not bound: the key changed while it was being bound';
        }
        $this->pending->forget($keyUuid);

        return 'bound';
    }

    /** @return array<string, mixed>|null */
    private function keyRow(string $keyUuid): ?array
    {
        $row = $this->connection->table('api_keys')->where('uuid', $keyUuid)->first();

        return is_array($row) ? $row : null;
    }

    private function workspaceExists(string $tenantUuid): bool
    {
        try {
            $row = $this->connection->table('tenants')->where('uuid', $tenantUuid)->first();
        } catch (\Throwable) {
            return false;
        }

        return is_array($row) && ($row['deleted_at'] ?? null) === null;
    }
}
