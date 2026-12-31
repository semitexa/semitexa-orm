# Changelog

Changes to `semitexa/orm` that a consuming application can notice. Sections are
`## <version> — <date>` (newest first); `## Unreleased` collects changes until the
next release tag. This file is machine-read by `update:changelog` and the OS
"What's new" surface — keep entries short and operator-facing.

## 2026.12.31.2212 — 2026-12-31

### Changed
- `DB_POOL_SIZE` is what a worker holds for a database (85-98 connections of four workers became 40).
  Each store built outside the container opened a pool of its own, so a worker could hold several
  times that many, and three applications used up the 500 of one MySQL server. The managers of a worker that connect alike
  share one pool now. Code that holds a connection and needs a second one while the pool is used up,
  as a transaction with a statement that goes past it, waits for nobody: it gets one above the size,
  which is closed when it comes back.
  If the log says "Connection pool exhausted", raise `DB_POOL_SIZE`.

## 2026.12.31.0130 — 2026-12-31

### Added
- `SqlDialect::textLike()` and `textOrder()`: what raw SQL searches and sorts a text column by to get the same answers on MySQL and SQLite, for example `'ORDER BY ' . DialectResolver::for($adapter)->textOrder('name')`. A dialect of your own has to have both.

### Changed
- With sealed code (`SEMITEXA_SEALED_CODE=1`) a worker does not load the resource and domain models of every installed package at its start any more, only the ones it maps: 1.3 MB less for each worker with every package installed. A mapper that names a class nobody has is refused at the start as before; one whose class is an interface, at its first use.

### Fixed
- On SQLite a queued message whose last attempt ran past its lease and then failed kept "Its lease ran out" for its reason. The dead letter says the error itself now, as on MySQL.
- An error that came after the message had been retried and had failed again replaced the newer reason in the dead letter (on MySQL). The newer one stays now.
- On SQLite a search did not find a word written in another case unless it was in Latin letters: `музей` missed `Музей`. An order by text put Є, І, Ї and Ґ outside the alphabet. `whereLike()`, `whereNotLike()`, `whereAnyLike()` and `orderBy()` answer there as on MySQL now, on databases that exist too; so a search for `г` also finds `ґ`, and `e` finds `é`. An update and a delete with `whereLike()` change those rows as well. A pattern of your own with `\%` or `\_` is still understood by MySQL alone: `LikePattern` escapes for both. The database file stays as it is, and `LIKE` in raw SQL is SQLite's own. **Check** long lists on SQLite sorted by a text column: the index no longer gives their order, so a page of 5,000 rows takes about 30 ms and of 50,000 rows about 230 ms. `=`, `whereIn()`, unique indexes and groups still tell the case apart on SQLite.
- On MySQL `orm:sync --allow-destructive` stopped with "1553 Cannot drop index" when an index that a foreign key rests on was given other columns, though another declared index was to serve the key: that one is made first now. An index that takes the name of another in other letters (`IDX_x`, `idx_x`) replaces it.
- On MySQL one `orm:sync --allow-destructive` drops a foreign key that is no longer declared and the index it rested on. The index took a second sync.
- On MySQL `orm:sync --allow-destructive` stopped with "1553 Cannot drop index", each time, at an undeclared unique index that a foreign key of a table it leaves alone points at. It leaves that index now and does the rest.
- On MySQL `orm:sync --allow-destructive` stopped once with "1553 Cannot drop index" or "1091 Can't DROP" where a new foreign key was declared for a column that had an undeclared index already. The key takes that index.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- On SQLite `orm:sync` stopped with "index uniq_<a>_<b> already exists" when two pivot tables have the same two columns, such as the
  members and the banned users of a group. The name has the table and a check sum in it there now. A pivot made before keeps the
  index it has, on MySQL too. One index name on two tables, such as `#[Index(name:)]` written twice, is refused before anything is
  changed, and the message names both.
- On SQLite `orm:sync` without `--allow-destructive` stopped with "index … already exists" when an index had to be made anew under its
  own name. It leaves that index as it is and does the rest now, as on MySQL. An index with a `WHERE` or an expression is made anew too.
- `orm:sync` takes an index whose name or columns are written in other letters (`UNIQ_x`, `uniq_x`) for the one that is there. It
  dropped and made it anew before, and without `--allow-destructive` stopped at "already exists".
- On MySQL `orm:sync --allow-destructive` stopped with "1553 Cannot drop index" when an `#[Index]` was declared for the column of a
  foreign key. The declared index is made now, and the one the key rests on is left to MySQL, which takes away the one it made itself.
- Two indexes of a table whose names differ only in their letters (`IDX_x`, `idx_x`) and that are not the same index are refused with
  a message. The database has one name for both, and the second declaration was the only one that counted.

## 2026.12.29.1016 — 2026-12-29

### Fixed
- `orm:sync` plans the same on every machine when two models share a table and declare a column differently. The model whose file
  was found first decided, so one machine planned a change (`NULL → NOT NULL`) of a table that another, on the same versions,
  called up to date. The first model by class name decides now, and `orm:sync` and `orm:status` name both models and what differs.
  Declare the column the same in both; until then a first sync may plan the change to the other definition.
- A schema change is not left without its history in silence. Where `var/migrations/history` cannot be written (a project mounted
  read-only, a full disk), the statements that were run are in the command's error output, with the directory. On MySQL a plan
  that stops half-way keeps the history of what was already done. `orm:sync --output=<file>` that cannot save the plan stops
  before it changes the database.
- On MySQL a relation that gets another `onDelete`, `onUpdate` or target, or whose column may be empty now or not any more, stopped the
  `orm:sync` of a deploy with "1826 Duplicate foreign key constraint name": dropping the old key was held back until
  `--allow-destructive`, and the new one was added under the name still taken. One statement replaces the key now, together with
  what changes of its own column, and needs no flag unless that change does. Rows that the new key refuses leave the old one in place, and the message
  names the key. The new one has another name than the old: `fk_<table>_<column>`, or that with a mark at its end, cut before the mark
  where it would pass the 64 characters MySQL allows. Where the
  column it points at, or did, gets another type or `AUTO_INCREMENT` at the same time, the old key has to go first: both wait
  for `--allow-destructive`, and the rest of the sync is done. A new key waits as well where its own column, or the one it points
  at, keeps its old type until then.
- On SQLite a new table had two foreign keys on one column when both sides of a relation declare it (`#[BelongsTo]` and
  `#[HasMany]`). Where one side says `CASCADE` and the other nothing, the order of the models decided which of the two won, and every
  later `orm:sync` was refused for the other. It has one, the same on every machine. A table that has the two
  already keeps them, and may be refused still, until it is made anew.
- `orm:sync` and `orm:status` name what two models of a table, or two sides of a relation, say of a foreign key in two ways
  (`ON DELETE`, `ON UPDATE`, the table), a relation that has no key or no pivot table because another model has one
  of the same name, and a column that only one of two models calls `#[Deprecated]`. A default written as a number in one model and as its
  text in the other (`0`, `'0'`) is named no more, nor are two ways to give a key that the database does not number (`manual`, `uuid`).
- `ResourceModelFactory` makes a model whose column is nullable and whose property is not (a time every new row has and an old one
  may lack). It gave the property null and died with a `TypeError`.

## 2026.12.27.0436 — 2026-12-27

### Fixed
- `orm:sync` makes both of two foreign keys whose names come out the same: `user.profile_image_id` and `user_profile.image_id` are both `fk_user_profile_image_id`. One of the two was left out, and no command said so. In MySQL, where a database has a name once, the key that is there keeps its own and the other gets one with a mark at its end; SQLite keeps no names. A MySQL database that lacks such a key gets it with the next `orm:sync`, which fails if rows of that table point at nothing, as with any new key.
- On SQLite a class can get a relation with a new column. `orm:sync` refused the whole plan for its foreign key ("requires table recreation"), so such a release could not be published there. A new column that may be empty, and has no default, brings its key along. A key on a column that is there, or on a new one that has to be given or has a default, is refused as before.
- On SQLite `orm:sync --dry-run` listed a change the sync refuses (another default of a column, a foreign key of a table that is there) among the safe ones and ended with success. It names such changes under "Refused operations" and ends with an error, as the sync itself does. `orm:status` counts them apart too.
- Rows made one after another are read back in that order when they are ordered by their ids. Ids made within one millisecond (`Uuid7::generate()`) were in no order, so two rows of one request could change places: a question and its answer in a chat, two entries of a journal. Each id is greater now than the one made before it in the same process, also when the clock stands still or steps back; between processes the order is that of their clocks, below the millisecond too, but for one whose clock was set back: its ids go on from the last one until the clock has caught up. Ids already stored stay as they are.

## 2026.12.26.2232 — 2026-12-26

### Fixed
- On MySQL a column that the code no longer has, and that has to be given, let `orm:sync` pass and every insert after it fail (`1364 Field … doesn't have a default value`), until a later sync dropped the column. It may be empty now from the sync that marks it for the drop, one marked by an earlier version from the next sync on; the rows that are there keep their values until a sync with `--allow-destructive` drops it. A primary key's column still has to be given. On a large table that sync takes longer: MySQL rebuilds the table, and whether it can be written meanwhile depends on the table and on the server.
- A row stored without such a column is empty there (`NULL`), and a version whose class demands a value fails when it reads that row: the one that still runs beside the new one, or the one you go back to. Give those rows a value before you go back; the `orm:sync` of that version stops until they have one (with MySQL's strict mode off it fills them in by itself). Or let the property be null one release before you remove it.
- When the code has such a column back and a row has no value for it, `orm:sync` names the column and says how many rows lack it. MySQL's own words for that are "Data truncated", "Invalid use of NULL value" or "used in a foreign key constraint".
- The mark leaves the rest of the column's definition alone. It took `ON UPDATE` and a collation of its own away, and MySQL refused the sync (`1062 Duplicate entry`) where two values of a unique key differ by that collation alone. A column with `DEFAULT CURRENT_TIMESTAMP` or an expression as its default stopped the whole sync (`1067 Invalid default value`).
- `orm:sync --allow-destructive` drops a foreign key before the column and the index it uses, and before a changed key takes its name again. MySQL refuses each of those while the key stands, so the sync stopped there every time.

## 2026.12.26.1220 — 2026-12-26

### Fixed
- `orm:sync` on SQLite passes over a column or a table that the code no longer has. It refused the whole sync ("requires table recreation"), so an app could not go back to the version before a new column, nor publish one that removes a column. Nothing of the kind is dropped on SQLite, with `--allow-destructive` or without: it stays with its data, and `orm:sync`, `orm:status` and the plan of `bin/semitexa update` name it on every run, and `orm:diff` no longer calls it a drop. A foreign key the code no longer has is named the same way: it is still in force.
- A column like that which has to be given and has no default would let the sync pass and every insert after it fail, so it may be empty from then on. When the code has the column back, it has to be given again; the sync is refused while a row has no value for it. SQLite can do this since 3.53, which the image has; on an older one such a column still refuses the sync.
- With SQLite 3.53 a column that only becomes nullable, or stops being it, is changed in place. Another type, another default or another primary key is still not made: the table would have to be recreated.
- A change that the rows refuse (a unique index over duplicates, an empty value where one is required) is named in the error. `orm:sync` printed the driver's words alone.

## 2026.12.25.0702 — 2026-12-25

### Fixed
- A driver written in capitals (`DB_DRIVER=SQLite`) names the database that is open. The adapter took the name in any case, but `orm:status`, `orm:fresh`, `preview:database` and the schema sync's lock were told the MySQL name from the same settings.
- Inside a transaction, a statement refused on a connection that does not throw (`PDO::ERRMODE_SILENT`) is an error like any other. It was read as a statement that changed no rows, and the transaction was committed.
- A job of the database queue is recorded as failed whatever its error says. The message was cut at 512 bytes, in Ukrainian often in the middle of a letter; MySQL refused the record (`1366 Incorrect string value`), the worker stopped and the error was lost. The same happened with a message in Latin-1. It keeps 512 characters now.

## 2026.12.17.1551 — 2026-12-17

### Added
- A machine caller that acts as one account (its principal implements core's `ActsForAccountInterface`, as a personal access token does) now reads and writes that account's `#[OwnerScoped]` rows. The owner is the account's id, never the credential's, and the caller stays a service with no session. A machine caller that acts as nobody is still nobody's account. `AmbientOwner::bindAccount()` binds an owner by account id.

## 2026.12.16.0831 — 2026-12-16

### Changed
- `orm:sync` and `bin/semitexa update` now apply one index change without `--allow-destructive`: a unique index recreated under the same name with every column it had plus more, such as a key that gains `owner_id`. Every row that was unique under the narrower key stays unique under the wider one, so this loses no data and cannot fail. A key that a foreign key points at stays destructive: a wider index no longer serves as its parent key. Every other index change is still planned as destructive.

## 2026.12.13.1727 — 2026-12-13

### Added
- `#[OwnerScoped(column: 'owner_id')]` keeps one account's rows apart from another's inside the same tenant. The repository filters every read by the signed-in account of the request, writes that account into the owner column whatever the model holds, and refuses an update or delete of another account's row the same way as a missing one. With nobody signed in and no owner named, the query throws `OwnerScopeMissingException` before any SQL runs. On the repository, `forOwner($id)` names the account (a queued job, a command) and `acrossOwners(SystemScopeToken::issue())` reads every account's rows; a bare query takes the same as `withOwnerScope(OwnerScope::of($id))` or `withOwnerScope(OwnerScope::across($token))`. `withoutTenantScope()` does not lift the owner scope.
- The account comes from `BindAmbientOwnerListener`, which binds the authenticated request's auth context once authorization ran; a service-authenticated caller (webhook, API credential) gets no account. An owner column of any type works: the id is cast to it (a `Binary(16)` uuid matches its bytes). It is coroutine-local: two requests of one worker never see each other's account, a new coroutine starts with none, and work run after the response keeps the request's.
- `bin/semitexa orm:owner-escapes [--json]` lists every `acrossOwners()` and `OwnerScope::across()` call in the project and its Semitexa packages, and every owner-scoped model with its owner column. `OwnerScopedModels::all()` gives the same model list to code such as account erasure or export. Within semitexa/orm only the named scope plumbing (`DomainRepository`) is left out, so a new call anywhere else in the ORM is listed too.
- `upsert()` refuses an owner-scoped model for now. The validator refuses an owner column the model does not declare, or one that is its primary key.

### Fixed
- A `#[ManyToMany]` naming one column as both `foreignKey` and `relatedKey` is refused at boot, naming the relation. Its pivot table had one key column, so a sync saved only one side; a relation to its own class needs two names (`user_id`, `friend_id`). A second declaration of one pivot table whose key names differ from the first is now an error from `orm:sync`, `orm:diff` and `ai:verify`; it was skipped, and its side wrote columns the table did not have. The two sides of one pivot (`Post::$tags`, `Tag::$posts`) name the same keys swapped and pass as before.
- `orm:diff` prints one `~ ALTER TABLE` section per table with every column and index change of that table. An added or dropped index used to follow the last column section with no heading of its own, so a `DROP INDEX` read as part of another table.
- `paginate()` and `paginateAs()` on an ordered query append the primary key, ascending, as the last order term unless it is already one. An order with ties left the order of the tied rows to the database, and MySQL changes it with the OFFSET: on 500 rows ordered by a three-value column, 25 pages of 20 showed 141 rows twice and 141 never. A query with no order and a model with no primary key are unchanged. The extra term can turn a sort that an index covered into a filesort; an index on (order columns, primary key) covers it again.
- The collection compiler breaks sort ties on the model's primary key, mapped through the field map, instead of a literal `id`, which named a column a model keyed on another property does not have.

## 2026.12.11.2245 — 2026-12-11

### Changed
- `SyncEngine` and `SmartUpsert` take the identifier quote from the connection's dialect (`SqlDialect::identifierQuote()`), and `SyncEngine` asks the dialect whether it speaks SQLite instead of checking for `SqliteAdapter`. A SQLite connection held by a `SingleConnectionAdapter` now gets SQLite DDL (it got MySQL's `ALTER TABLE … DROP INDEX`); MySQL and plain SQLite plan the same SQL as before.
- Schema sync leaves a transaction the caller already holds on the connection alone, also through a `LoggingAdapter`. It opens no second BEGIN, and it commits or rolls back only a transaction it opened itself. New `ReportsOpenTransactionInterface`, implemented by `SingleConnectionAdapter` and `LoggingAdapter`. A held SQLite connection now answers capability questions from its dialect, so replacing an index there runs inside a transaction.
- An `#[Index]` naming a column its table does not have is a schema error, not a warning: `orm:sync`, `orm:diff` and `ai:verify` refuse it, naming the class, the index and the table's columns. Until now MySQL refused the `CREATE INDEX` at sync, and SQLite silently indexed a constant (it reads an unknown double-quoted name as a string).

## 2026.12.11.0646 — 2026-12-11

### Changed
- A collection's `contains` filter and its search `q` match the term literally on SQLite too. They were escaped with a backslash and sent with no ESCAPE clause, and SQLite's LIKE has no default escape: a search for `50%` or `a_b` matched nothing. New `Semitexa\Orm\Query\LikePattern::contains()`, `startsWith()` and `endsWith()` escape `%`, `_` and `!` with `!`; `whereLike()`, `whereNotLike()` and `whereAnyLike()` take one and add `ESCAPE '!'`. A plain string is still sent as written.
- `SchemaCollector` and `SchemaReset` ask the dialect for the default column types, the table list, foreign-key checks and whether foreign keys are dropped first, instead of comparing the driver to `'sqlite'`. `SqlDialect` gains `defaultStringType()`, `integerType()`, `tablesQuery()`, `foreignKeyChecks()` and `dropsForeignKeysBeforeTables()`; the SQL each sends is unchanged.
- `TransactionManager` and `SharedTestTransaction` ask the adapter what it can do instead of checking for `SqliteAdapter`. An adapter that runs every statement on one connection it holds implements the new `HoldsOneConnectionInterface` (`SqliteAdapter` does), and the driver a test transaction is shared under comes from `DialectResolver`. Behaviour is the same on MySQL and SQLite. A third-party adapter with one held connection can implement the interface to get serialised transactions, opened with the statement its dialect names in the new `SqlDialect::beginWriteTransaction()` (`BEGIN IMMEDIATE` on SQLite, `START TRANSACTION` on MySQL).

## 2026.12.09.2004 — 2026-12-09

### Changed
- On MySQL, an `UPDATE`'s row count is now the rows it matched, as on SQLite and PostgreSQL, not the rows it changed. The ORM's connections set `PDO::MYSQL_ATTR_FOUND_ROWS`. An `UPDATE` that writes the values a row already holds now reports 1 instead of 0, so a compare-and-set or lock renewal that writes the same value no longer reads as a miss. Code that took a count above 0 to mean "something changed" must compare the values itself. `orm:seed`'s inserted/updated/unchanged counts are unchanged.

### Fixed
- Eager loading of relations on a large set of parents sends one `IN (...)` query per 1,000 of them instead of one for all. A single list failed past the driver's placeholder limit (SQLite 32,766, MySQL 65,535), and binding slowed with the square of its length: on SQLite, 20,000 parents took 3.05 s and now take 0.38 s, and 40,000 took 11.7 s and now take 0.72 s. Results are the same.
- `update()` and `delete()` of an aggregate with no `#[Version]` no longer succeed when no row has its id (deleted by another request, or never written). They throw `RowNotFoundException`, a `StaleAggregateException`, so code that already catches a stale write catches this too. A soft delete, and an update with no column to write, are covered the same way. A tenant-scoped resource keeps throwing `TenantScopeViolationException`, which does not say whether the row exists. Behaviour change: a caller that relied on a silent no-op for a missing row must now catch it. An update that writes the stored values still matches its row (on MySQL too, see above) and does not throw.
- On SQLite, a transaction that reads and then writes no longer fails at once with "database is locked" when another process wrote to the same file in between. `TransactionManager` opens its transactions with `BEGIN IMMEDIATE`, so a writer waits up to `busy_timeout` for the lock. SQLite's BUSY error is now a `LockWaitTimeoutException`, which `runWithRetry()` replays. Behaviour change: on SQLite, a `run()` takes the write lock at its start even when it only reads, so two transactions on one file run one after the other.

## 2026.12.09.0946 — 2026-12-09

### Fixed
- `orm:seed` no longer overwrites a row that already holds a seed row's value under another unique index. On MySQL, `ON DUPLICATE KEY UPDATE` fired on that key and replaced the user's row, reported as an insert; on SQLite the batch threw. Both now refuse the batch before writing anything, naming the table, the index, the seed row and the row it would have overwritten.

### Security
- A value written into the SQL text itself (a raw fragment, a hand-built statement) no longer reaches the query recorder (Observatory traces) or the slow-query log as it was: quoted string literals are kept as `'?'`, while numbers, placeholders, identifiers and comments stay. A statement whose literal never closes is kept as its keyword and first table only. Only bindings were redacted before.

## 2026.12.09.0110 — 2026-12-09

### Fixed
- A callback in `run()` that catches a `DeadlockException` (or a `ConnectionLostException`)
  and carries on no longer writes outside the transaction. The server had already rolled
  it back, so the rows before the deadlock were gone and the rows after it were committed
  one by one, and `run()` then failed with an untyped "There is no active transaction".
  Now every later statement in it, and a nested `run()`, throws the new
  `TransactionAbortedException` (its `getPrevious()` is the deadlock), and `run()` throws
  the deadlock itself, which `runWithRetry()` replays. A caught `LockWaitTimeoutException`
  is unchanged: MySQL keeps that transaction open, and it commits.
- The same holds under a test transaction (`SharedTestTransaction`, which every `run()`
  in a test nests in): after a caught deadlock the statements that follow are refused.

### Changed
- A `#[Column]` modifier its type does not use is a schema error naming the property, the
  class and the modifier, as a type mismatch is. Before, it was dropped without a word:
  `Int, length: 50` became `INT`, `Datetime, length: 6` became `DATETIME`, and a
  `Decimal` with no `precision` or `scale` became `DECIMAL(10,0)`, so MySQL stored `19.99`
  as `20`. `length` belongs to `Varchar`, `Char` and `Binary`. `precision` and `scale`
  belong to `Decimal`, which needs both. The rule is the same for `SqliteType`. No column
  in the shipped packages is affected.
- `where()` and `orWhere()` with a `null` value are refused (`InvalidArgumentException`
  naming the column and `whereNull()`/`whereNotNull()`), on `UpdateQuery`, `DeleteQuery`
  (`execute($column, null)` too) and `ResourceModelQuery`, with any operator. They bound
  `column = NULL`, which matches no row: a delete by a null parent removed nothing, and
  `!= null` matched nothing either, silently. Code that passed `null` and expected no
  match now throws: use `whereNull()`/`whereNotNull()`, or skip the condition. Not read
  as `IS NULL`, so a null that arrives by accident (a missing tenant id) fails instead
  of widening the match.

## 2026.12.08.0801 — 2026-12-08

### Fixed
- The `database` queue transport renews a message's lease while its job runs. Before, a
  job longer than the lease (300 s) was claimed by a second consumer and ran twice. In a
  coroutine a timer renews it; in `queue:work` a `SIGALRM` does (needs pcntl), so a
  `sleep()` or `usleep()` running in a job when the renewal comes due (every third of
  the lease) returns early, and a blocking call longer than about two thirds of the lease
  can still let it run out.
- A job that finishes or fails after its lease was lost is now logged as a warning
  (channel `orm`) with the queue, the message id and how long it ran.

### Added
- `QUEUE_LEASE_SECONDS` (default 300): how long a claim of the `database` queue
  transport holds without a renewal, and so how soon a dead worker's job is retried.

## 2026.11.25.1338 — 2026-11-25

### Deprecated
- `RepositoryInterface` as a whole. Nothing implements it, and `DomainRepository`, the
  ORM's repository, does not: its `findAll()` and `findBy()` take relations and a
  nullable limit the interface lacks. Type against `DomainRepository`, or declare a
  module's own repository contract and satisfy it with `#[SatisfiesRepositoryContract]`.

## 2026.11.25.0522 — 2026-11-25

### Deprecated
- `FilterableTrait`, `FilterableResourceInterface`, `RepositoryInterface::find()` and
  `findOne()`, which take the criteria such a resource collects, and
  `ResourceMetadata::getFilterableColumns()`, which only the trait reads. A `final readonly`
  resource model that uses the trait fails to load: the trait holds mutable state. A
  legacy non-readonly `#[FromTable]` class can still use it, and its own
  `getFilterCriteria()` returns what it collected, but no built-in repository reads
  those criteria. `#[Filterable]` adds an index. To filter, pass criteria to
  `findBy()` or use `query()->where()`. They will be removed in a later release.

### Fixed
- A `#[Filterable]` index is now created when another resource on the same table
  declared the column first. Before, a slice that filters by a column its base declares
  without `#[Filterable]` got no index, because the schema stopped at the column it
  already had. `orm:diff` now shows the missing index on such tables.

## 2026.10.08.0620 — 2026-10-08

### Changed
- **Owned relations must be typed `array|RelationState`.** A plain `array` is
  refused: saving a model whose relation was never loaded deleted its rows.
- **DECIMAL hydrates as an exact string** (`"19.90"`); a `float` property still
  gets a float.

### Added
- `AggregateWriteEngine::write()`, `OrmManager::query()`, `countByDay()`,
  `gte` / `lte` filters.
