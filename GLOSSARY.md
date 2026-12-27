# MySQL replication

## Language

**Binary JSON decoding**

Translating one MySQL binary JSON payload to the JSON text returned for a JSON column.

**Binlog event decoding**:
Interpreting an unframed binlog response, applying required replication-position and table-map updates plus configured filters, and producing at most one DTO for subscriber dispatch.

**Column decoding**:
Reading a column's wire metadata from a table map and using it with schema information to decode that column's value in a row event.

**MySQL packet framing**:
Writing a payload with its MySQL packet length and sequence ID, and reading a complete response by assembling continuation packets and applying the requested status check.

**Replication progress (`BinLogCurrent`)**:
Replication progress (`BinLogCurrent`) is shared live state rather than a snapshot. An event's position records its own header position, while its shared progress reference reflects updates from later events as well.
GTID progress is the completed MySQL GTID set or MariaDB domain positions in shared replication progress. A pending group contributes only on completion, even when subscribers filter its events. Rollback discards the pending group.

**Replication stream initialization**:
Setting up the authenticated replication session, registering the replica, requesting a binlog dump from the selected starting point, and updating shared replication progress as the corresponding exchanges succeed.

**Row event decoding**:
Tracking per-table schema mappings across table-map and rotation events, enforcing database/table filters and schema metadata lookup, and decoding row-change binary column payloads into `TableMapDTO` or row-change DTOs without altering `BinLogCurrent`.
