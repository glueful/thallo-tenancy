<?php

declare(strict_types=1);

namespace Thallo\Tenancy\ApiKeyBinding;

use Glueful\Database\Connection;

/**
 * API keys waiting for a workspace binding, in `thallo_tenant_api_key_bindings`.
 *
 * An API key's workspace is the framework binding on `api_keys` (binding_type `tenant`,
 * binding_id the workspace uuid), set when the key is created and never changed. The framework
 * refuses to create one, and refuses a bound key at login, while workspaces are not enforced. So
 * a key meant for the single store, on a site with workspaces off, is recorded here instead, with
 * that store's workspace uuid. {@see ApiKeyBindingTransition} binds exactly these keys when
 * workspaces are turned on, and records them again when workspaces are turned off.
 *
 * On a site with workspaces on, a row here is a binding not yet copied to its key (a site that
 * bound keys before this table became a record): {@see ApiKeyBindingTransition::copyRecorded()}
 * copies it, and until then the key is refused ({@see self::isPending()}).
 */
final class PendingApiKeyBindings
{
    private const TABLE = 'thallo_tenant_api_key_bindings';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function record(string $apiKeyUuid, string $tenantUuid): void
    {
        $now = date('Y-m-d H:i:s');
        $existing = $this->connection->table(self::TABLE)->where('api_key_uuid', $apiKeyUuid)->first();
        if ($existing === null) {
            $this->connection->table(self::TABLE)->insert([
                'api_key_uuid' => $apiKeyUuid,
                'tenant_uuid' => $tenantUuid,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return;
        }

        $this->connection->table(self::TABLE)
            ->where('api_key_uuid', $apiKeyUuid)
            ->update(['tenant_uuid' => $tenantUuid, 'updated_at' => $now]);
    }

    public function forget(string $apiKeyUuid): void
    {
        $this->connection->table(self::TABLE)->where('api_key_uuid', $apiKeyUuid)->delete();
    }

    /** The workspace a key is waiting for, or null. */
    public function tenantFor(string $apiKeyUuid): ?string
    {
        $row = $this->connection->table(self::TABLE)->where('api_key_uuid', $apiKeyUuid)->first();

        return is_array($row) && is_string($row['tenant_uuid'] ?? null) ? $row['tenant_uuid'] : null;
    }

    public function isPending(string $apiKeyUuid): bool
    {
        return $this->tenantFor($apiKeyUuid) !== null;
    }

    /** A rotated key's successor waits for the same workspace. */
    public function carry(string $fromApiKeyUuid, string $toApiKeyUuid): void
    {
        $tenantUuid = $this->tenantFor($fromApiKeyUuid);
        if ($tenantUuid !== null) {
            $this->record($toApiKeyUuid, $tenantUuid);
        }
    }

    /** @return list<string> keys waiting for $tenantUuid */
    public function keysFor(string $tenantUuid): array
    {
        $rows = $this->connection->table(self::TABLE)->where('tenant_uuid', $tenantUuid)->get();

        return array_values(array_map('strval', array_column($rows, 'api_key_uuid')));
    }

    /** @return array<string, string> api key uuid => workspace uuid, every record */
    public function all(): array
    {
        $out = [];
        foreach ($this->connection->table(self::TABLE)->orderBy('id', 'asc')->get() as $row) {
            $out[(string) $row['api_key_uuid']] = (string) $row['tenant_uuid'];
        }

        return $out;
    }
}
