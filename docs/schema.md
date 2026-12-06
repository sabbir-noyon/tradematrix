# TradeMatrix storage schema

Schema version 2 uses the active WordPress site's table prefix followed by
tmx_. The [schema definition](../src/Infrastructure/Database/SchemaDefinition.php)
is the executable specification for types, nullability, defaults, constraints
and indexes. Every table uses InnoDB and the site's validated utf8mb4
collation. Currency codes use ASCII binary collation. Timestamps use UTC
with microsecond precision. Numeric resource IDs and revisions fit signed
64-bit PHP integers. REST represents them as decimal strings.

| Table suffix | Key and supporting indexes | Important constraints |
| --- | --- | --- |
| tmx_config | Primary key id | Only id 1. Versions and revisions are positive. Flags and readiness are Boolean. Currency is an uppercase three-letter code and scale is 0, 2 or 3. A nullable BINARY(16) binding observation token requires pricing disabled and review pending whenever it is populated. |
| tmx_rules | Auto-increment id primary key. Index on status, priority, id. | Nonempty label, signed small-integer priority, positive version, and explicit status, group, target, mode and allow-zero domains. Currency and scale are either both absent or both valid. |
| tmx_rule_groups | Primary key rule_id, group_key. Index on group_key, rule_id. | Managed group 1 or 2 and positive rule ID. |
| tmx_rule_targets | Primary key rule_id, target_kind, object_id. Index on target_kind, object_id, rule_id. | Product/variation or category kind and positive IDs. |
| tmx_rule_tiers | Primary key rule_id, min_qty. | Quantity 1–10,000. Adjustment kind 1 percentage, 2 amount off or 3 fixed price. Value is unsigned DECIMAL(9,3). A percentage must be at most 100 and exact to two decimal places. |
| tmx_mutations | Primary key operation_id. | UUID stored in BINARY(16), normalized SHA-256 digest in BINARY(32). Rule and configuration outcomes are applied and include a positive pricing revision. Group outcomes are pending, applied or failed with reconciliation. Their pricing revision is null. All resource IDs and versions are positive. |
| tmx_group_state | Primary key subject_id. | Positive subject ID and revision, with nullable pending operation UUID. |
| tmx_group_audit | Primary key operation_id. Indexes on subject_id, outcome and completed_at. | Positive actor and subject IDs. Current membership mask 0–3, desired group 0–2. Pending entries have no completion timestamp. Settled entries require one. |

The three rule child tables have restrictive foreign keys to the rule header.
The application enforces selector and child agreement, flat versus tiered
thresholds, canonical decimal input, currency binding and native object
existence. Tier and target counts and the active rule limit are aggregate
invariants under the configuration row lock. Native WordPress tables have no
foreign key dependency on the plugin. Group state, audit and replay receipt
consistency belongs to the application transaction.

## Migration and recovery

The site option tmx_schema_owner_v1 claims an unused table namespace before
the first DDL statement. A name already in use without a matching ownership
option stops installation. This option records migration ownership. The
configuration row supplies readiness, revision and epoch.

The installer serializes by site with a MariaDB advisory lock and creates the
configuration table and row first. A new row starts with pricing disabled,
revision 1, a random 16-byte epoch and schema state 0. The remaining tables
follow. The installer checks engines, collations, columns, key layouts, CHECK
expressions and foreign keys before setting readiness to 1. An interrupted
installation can continue with the same ownership record and matching tables.
Version 2 adds the pending binding token and its CHECK constraint in one
ALTER TABLE statement. Before the ALTER, activation marks version 1 as
maintenance, disables pricing, requires review and advances the revision
under the configuration row lock. If the process stops after the ALTER, a
later activation accepts only the exact version 2 shape plus the durable
version 1 maintenance marker. It validates all eight tables before marking
version 2 ready. A ready version 2 reactivation advances the revision and
requires review while retaining the epoch, original monetary binding, pending
token, rules, receipts and membership data. A schema mismatch requires
operator recovery.

Preserve the site ownership option and all plugin tables in a database backup.
Complete the application's guarded restore epoch rotation before resuming
mutation traffic on any restored TradeMatrix database. Deactivation and
uninstall retain storage under the default policy.

## Connection guarantees

TradeMatrix opens a distinct native mysqli/mysqlnd session against the same
server and database as the core WordPress connection. It checks server
identity, writable configuration, absence of ambient transactions and
advisory lock ownership where required. It requires MariaDB 10.11 or later
for this adapter. Database drop-ins, clustered routing and custom mysqli
client flags are unsupported by this adapter. The validated transport
settings do not constitute a compatibility declaration for every topology.

The native connection uses strict SQL mode and explicit UTC. Business
transactions accept only reads and DML on that pinned session. Snapshot
reads use read-only repeatable read with a consistent snapshot. A failed SQL
operation rolls back when possible. An unconfirmed write commit disposes of
the session and signals ambiguous outcome so the application can check the
durable receipt through a new verified connection. There is no automatic
reconnection or statement replay inside the transaction.
