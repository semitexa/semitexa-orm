<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Schema;

use Semitexa\Orm\Domain\Enum\ForeignKeyAction;
use Semitexa\Orm\Domain\Model\ColumnDefinition;
use Semitexa\Orm\Domain\Model\ForeignKeyDefinition;
use Semitexa\Orm\Domain\Model\IndexDefinition;
use Semitexa\Orm\Domain\Model\TableDefinition;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Orm\Adapter\DatabaseType;
use Semitexa\Orm\Adapter\DialectResolver;
use Semitexa\Orm\Adapter\MySqlType;
use Semitexa\Orm\Adapter\SqliteType;
use Semitexa\Orm\Attribute\Aggregate;
use Semitexa\Orm\Attribute\BelongsTo;
use Semitexa\Orm\Attribute\Column;
use Semitexa\Orm\Attribute\Connection;
use Semitexa\Orm\Attribute\Deprecated;
use Semitexa\Orm\Attribute\Filterable;
use Semitexa\Orm\Attribute\FromTable;
use Semitexa\Orm\Attribute\HasMany;
use Semitexa\Orm\Attribute\Index;
use Semitexa\Orm\Attribute\ManyToMany;
use Semitexa\Orm\Attribute\OneToOne;
use Semitexa\Orm\Attribute\PrimaryKey;
use Semitexa\Orm\Attribute\TenantScoped;

class SchemaCollector
{
    /** @var string[] */
    private array $errors = [];

    /** @var string[] */
    private array $warnings = [];
    private PivotKeyLedger $pivotKeys;
    private SharedColumnLedger $sharedColumns;

    /**
     * @param string $driver The database driver ('mysql' or 'sqlite')
     */
    public function __construct(
        private ?ClassDiscovery $classDiscovery = null,
        private readonly string $driver = 'mysql',
        private readonly ?string $connectionNameFilter = null,
    ) {}

    /**
     * @return array<string, TableDefinition>
     */
    public function collect(): array
    {
        $this->errors = [];
        $this->warnings = [];
        $this->pivotKeys = new PivotKeyLedger();
        $this->sharedColumns = new SharedColumnLedger();

        // A name discovery returns but cannot load (a stale index) is reported.
        $classes = array_values(array_filter($discovered = $this->classDiscovery()->findClassesWithAttribute(FromTable::class), 'class_exists'));
        foreach (array_diff($discovered, $classes) as $missing) {
            $this->errors[] = "Class '{$missing}' carries #[FromTable] but cannot be loaded.";
        }
        sort($classes); // the order they are found in is the machine's, and the first model of a table decides
        $this->reportUninspected();
        /** @var array<string, TableDefinition> $tables */
        $tables = [];

        foreach ($classes as $className) {
            if (!$this->matchesConnectionFilter($className)) {
                continue;
            }

            $this->processClass($className, $tables);
        }

        $filteredClasses = array_values(array_filter($classes, fn (string $className): bool => $this->matchesConnectionFilter($className)));
        $this->addPivotTables($filteredClasses, $tables);

        foreach ($tables as $table) {
            array_push($this->warnings, ...$table->validate());
            array_push($this->errors, ...$table->indexColumnErrors());

            $primaryKey = $table->getPrimaryKey();
            if ($primaryKey !== null && $primaryKey->nullable) {
                $this->errors[] = "Table '{$table->name}': primary key column '{$primaryKey->name}' cannot be nullable.";
            }
        }

        $this->resolveForeignKeys($tables);

        return $tables;
    }

    /** @param class-string $className */
    private function matchesConnectionFilter(string $className): bool
    {
        if ($this->connectionNameFilter === null) {
            return true;
        }

        $ref = new \ReflectionClass($className);
        $attrs = $ref->getAttributes(Connection::class);
        $connectionName = $attrs !== [] ? $attrs[0]->newInstance()->name : 'default';

        return $connectionName === $this->connectionNameFilter;
    }

    /** @return string[] */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /** @return string[] */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param class-string $className
     * @param array<string, TableDefinition> $tables
     */
    private function processClass(string $className, array &$tables): void
    {
        $ref = new \ReflectionClass($className);
        $fromTableAttrs = $ref->getAttributes(FromTable::class);

        if (empty($fromTableAttrs)) {
            return;
        }

        /** @var FromTable $fromTable */
        $fromTable = $fromTableAttrs[0]->newInstance();
        $tableName = $fromTable->name;

        $this->assertValidIdentifier($tableName, "table name in '{$className}'");

        if (!isset($tables[$tableName])) {
            $tables[$tableName] = new TableDefinition($tableName);
        }

        $table = $tables[$tableName];

        // Collect properties from the class and its traits
        $properties = $this->getAllProperties($ref);

        foreach ($properties as $property) {
            $this->processProperty($property, $table, $className);
        }

        // Collect class-level Index attributes
        $indexAttrs = $ref->getAttributes(Index::class);
        foreach ($indexAttrs as $indexAttr) {
            /** @var Index $index */
            $index = $indexAttr->newInstance();
            /** @var array<string> $columns */
            $columns = array_values(array_filter($index->columns, static fn (mixed $column): bool => is_string($column) && $column !== ''));
            if ($columns === [] || count($columns) !== count($index->columns)) {
                $this->errors[] = "Table '{$table->name}': #[Index] columns must be non-empty strings.";
                continue;
            }

            $table->addIndex(new IndexDefinition(
                columns: $columns,
                unique: $index->unique,
                name: $index->name,
            ), declaredBy: $className);
        }

        // Only without a declared tenant column: a second, NOT NULL tenant_id failed every insert.
        $tenantAttrs = $ref->getAttributes(TenantScoped::class);
        if ($tenantAttrs !== []) {
            $tenantColumn = 'tenant_id';
            if ($tenantAttrs[0]->newInstance()->column === null && !$this->sharedColumns->isDeclaredBy($className, $tableName, $tenantColumn)) {
                $implied = new ColumnDefinition(
                    name: $tenantColumn,
                    type: $this->resolveDefaultType(),
                    phpType: 'string',
                    nullable: false,
                    length: 64,
                    propertyName: 'tenantId',
                );
                $this->sharedColumns->check($tableName, $implied, $className, $this->warnings);
                if ($table->getColumn($tenantColumn) === null) {
                    $table->addColumn($implied);
                }
            }
        }
    }

    /**
     * @param \ReflectionClass<object> $ref
     * @return \ReflectionProperty[]
     */
    private function getAllProperties(\ReflectionClass $ref): array
    {
        $properties = $ref->getProperties();
        $seen = [];
        $result = [];

        foreach ($properties as $prop) {
            if (!isset($seen[$prop->getName()])) {
                $seen[$prop->getName()] = true;
                $result[] = $prop;
            }
        }

        return $result;
    }

    private function processProperty(\ReflectionProperty $property, TableDefinition $table, string $className): void
    {
        $columnAttrs = $property->getAttributes(Column::class);
        $pkAttrs = $property->getAttributes(PrimaryKey::class);
        $deprecatedAttrs = $property->getAttributes(Deprecated::class);

        // Relation attributes
        $this->processRelations($property, $table);

        // Aggregate — no column processing needed
        if (!empty($property->getAttributes(Aggregate::class))) {
            return;
        }

        if ($columnAttrs === []) {
            // Skip internal state: a __* property is no column (deprecated FilterableTrait's __filterCriteria).
            if (str_starts_with($property->getName(), '__')) {
                return;
            }
            // Property without #[Column] in a Resource class — error unless it's a relation
            if ($property->getAttributes(BelongsTo::class) === []
                && $property->getAttributes(HasMany::class) === []
                && $property->getAttributes(OneToOne::class) === []
                && $property->getAttributes(ManyToMany::class) === []
            ) {
                $this->errors[] = "Property '{$property->getName()}' in '{$className}' has no #[Column] attribute.";
            }
            return;
        }

        /** @var Column $column */
        $column = $columnAttrs[0]->newInstance();

        $isPrimaryKey = !empty($pkAttrs);
        $pkStrategy = 'auto';
        if ($isPrimaryKey) {
            /** @var PrimaryKey $pk */
            $pk = $pkAttrs[0]->newInstance();
            $pkStrategy = $pk->strategy;

            // string PK without explicit strategy
            $phpType = $this->resolvePhpType($property);
            if ($phpType === 'string' && $pkStrategy === 'auto') {
                $this->errors[] = "Property '{$property->getName()}' in '{$className}': string primary key requires explicit strategy.";
            }

            // uuid strategy requires Binary or Varchar column type
            if ($pkStrategy === 'uuid') {
                /** @var Column $colCheck */
                $colCheck = $columnAttrs[0]->newInstance();
                $isBinaryOrVarchar = ($colCheck->type instanceof MySqlType && in_array($colCheck->type, [MySqlType::Binary, MySqlType::Varchar], true))
                    || ($colCheck->type instanceof SqliteType && in_array($colCheck->type, [SqliteType::Binary, SqliteType::Varchar], true));
                if (!$isBinaryOrVarchar) {
                    $this->errors[] = "Property '{$property->getName()}' in '{$className}': uuid strategy requires Binary or Varchar column type.";
                }
            }
        }

        $isDeprecated = !empty($deprecatedAttrs);
        $phpType = $this->resolvePhpType($property);
        $propertyName = $property->getName();
        $columnName   = $column->name ?? $propertyName;

        // The PHP type against the column type, then the column's modifiers against its type.
        $this->validateTypeMatch($phpType, $column->type, $propertyName, $className);
        array_push($this->errors, ...ColumnModifiers::problems($column, $propertyName, $className));

        $nullable = $column->nullable || ($property->getType() instanceof \ReflectionNamedType && $property->getType()->allowsNull());
        if ($isPrimaryKey) {
            $nullable = false;
        }

        $this->assertValidIdentifier($columnName, "column '{$columnName}' in '{$className}'");

        $colDef = new ColumnDefinition(
            name: $columnName,
            type: $column->type,
            phpType: $phpType,
            nullable: $nullable,
            length: $column->length,
            precision: $column->precision,
            scale: $column->scale,
            default: $column->default,
            isPrimaryKey: $isPrimaryKey,
            pkStrategy: $pkStrategy,
            isDeprecated: $isDeprecated,
            propertyName: $propertyName,
        );

        // Auto-index for #[Filterable] columns (single-column, non-unique), also when another resource declared the column first
        if (!empty($property->getAttributes(Filterable::class))) {
            $indexName = 'idx_' . $table->name . '_' . $columnName;
            $table->addIndex(new IndexDefinition(
                columns: [$columnName],
                unique: false,
                name: $indexName,
            ));
        }

        // Multiple Resources can map to the same table (e.g. base + projection); merge schema — skip column if already defined
        $this->sharedColumns->check($table->name, $colDef, $className, $this->warnings);
        if ($table->getColumn($columnName) !== null) {
            return;
        }

        $table->addColumn($colDef);

        if ($isDeprecated) {
            $this->checkDeprecatedUsage($columnName, $table);
        }
    }

    private function processRelations(\ReflectionProperty $property, TableDefinition $table): void
    {
        $propName = $property->getName();

        foreach ($property->getAttributes(BelongsTo::class) as $attr) {
            /** @var BelongsTo $rel */
            $rel = $attr->newInstance();
            $table->addRelation($propName, 'belongs_to', $rel->target, $rel->foreignKey, null, null, $rel->onDelete, $rel->onUpdate);
        }

        foreach ($property->getAttributes(HasMany::class) as $attr) {
            /** @var HasMany $rel */
            $rel = $attr->newInstance();
            $table->addRelation($propName, 'has_many', $rel->target, $rel->foreignKey, null, null, $rel->onDelete, $rel->onUpdate);
        }

        foreach ($property->getAttributes(OneToOne::class) as $attr) {
            /** @var OneToOne $rel */
            $rel = $attr->newInstance();
            $table->addRelation($propName, 'one_to_one', $rel->target, $rel->foreignKey, null, null, $rel->onDelete, $rel->onUpdate);
        }

        foreach ($property->getAttributes(ManyToMany::class) as $attr) {
            $rel = $attr->newInstance(); // ReflectionAttribute<ManyToMany>
            $this->pivotKeys->check($rel->pivotTable, $rel->foreignKey, $rel->relatedKey, $property->class . '::$' . $propName, $this->errors);
            $table->addRelation($propName, 'many_to_many', $rel->target, $rel->foreignKey, $rel->pivotTable, $rel->relatedKey, $rel->onDelete, $rel->onUpdate);
        }
    }

    private function resolvePhpType(\ReflectionProperty $property): string
    {
        $type = $property->getType();

        if ($type instanceof \ReflectionNamedType) {
            return $type->getName();
        }

        if ($type instanceof \ReflectionUnionType) {
            $types = array_map(
                fn(\ReflectionNamedType $t) => $t->getName(),
                array_filter($type->getTypes(), fn($t) => $t instanceof \ReflectionNamedType && $t->getName() !== 'null'),
            );
            return $types[0] ?? 'mixed';
        }

        return 'mixed';
    }

    private function validateTypeMatch(string $phpType, DatabaseType $sqlType, string $propName, string $className): void
    {
        // Backed enums: StringBackedEnum → Varchar/Text, IntBackedEnum → Int/Bigint
        if (enum_exists($phpType)) {
            $ref = new \ReflectionEnum($phpType);
            if ($ref->isBacked()) {
                $backing = $ref->getBackingType();
                $phpType = $backing instanceof \ReflectionNamedType ? $backing->getName() : $phpType;
            } else {
                $this->errors[] = "Property '{$propName}' in '{$className}': non-backed enum '{$phpType}' cannot be mapped to a database column.";
                return;
            }
        }

        $valid = match (true) {
            $sqlType instanceof MySqlType => $this->validateMySqlTypeMatch($phpType, $sqlType),
            $sqlType instanceof SqliteType => $this->validateSqliteTypeMatch($phpType, $sqlType),
            default => true,
        };

        if (!$valid) {
            $driverName = $sqlType instanceof MySqlType ? 'MySQL' : 'SQLite';
            $typeName = $sqlType->canonicalName();
            $this->errors[] = "Property '{$propName}' in '{$className}': PHP type '{$phpType}' is incompatible with {$driverName} type '{$typeName}'.";
        }
    }

    private function validateMySqlTypeMatch(string $phpType, MySqlType $sqlType): bool
    {
        return match ($sqlType) {
            MySqlType::Varchar, MySqlType::Char,
            MySqlType::Text, MySqlType::MediumText,
            MySqlType::LongText, MySqlType::Time        => in_array($phpType, ['string', 'mixed']),
            MySqlType::Json                             => in_array($phpType, ['string', 'array', 'mixed']),
            MySqlType::TinyInt, MySqlType::SmallInt,
            MySqlType::Int, MySqlType::Bigint,
            MySqlType::Year                             => in_array($phpType, ['int', 'mixed']),
            MySqlType::Float, MySqlType::Double         => in_array($phpType, ['float', 'mixed']),
            MySqlType::Decimal                          => in_array($phpType, ['string', 'float', 'mixed']),
            MySqlType::Boolean                          => in_array($phpType, ['bool', 'int', 'mixed']),
            MySqlType::Datetime, MySqlType::Timestamp,
            MySqlType::Date                             => in_array($phpType, ['DateTimeImmutable', 'DateTime', 'string', 'mixed']),
            MySqlType::Blob, MySqlType::Binary          => in_array($phpType, ['string', 'mixed']),
        };
    }

    private function validateSqliteTypeMatch(string $phpType, SqliteType $sqlType): bool
    {
        return match ($sqlType) {
            SqliteType::Varchar, SqliteType::Char,
            SqliteType::Text, SqliteType::Time       => in_array($phpType, ['string', 'mixed']),
            SqliteType::Datetime, SqliteType::Date   => in_array($phpType, ['DateTimeImmutable', 'DateTime', 'string', 'mixed']),
            SqliteType::Json                          => in_array($phpType, ['string', 'array', 'mixed']),
            SqliteType::TinyInt, SqliteType::SmallInt,
            SqliteType::Int, SqliteType::Bigint       => in_array($phpType, ['int', 'mixed']),
            SqliteType::Float, SqliteType::Double,
            SqliteType::Decimal                       => in_array($phpType, ['float', 'mixed']),
            SqliteType::Boolean                       => in_array($phpType, ['bool', 'int', 'mixed']),
            SqliteType::Blob, SqliteType::Binary      => in_array($phpType, ['string', 'mixed']),
        };
    }

    /**
     * Validate that a SQL identifier (table or column name) contains only
     * safe characters: letters, digits, and underscores, starting with a
     * letter or underscore. Identifiers come from PHP attributes, not user
     * input, but a typo or malformed name would silently produce broken SQL.
     * Throwing early gives a clear error at schema-collect time.
     */
    private function assertValidIdentifier(string $name, string $context): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException(
                "Invalid SQL identifier for {$context}: '{$name}'. "
                . "Only letters, digits and underscores are allowed, starting with a letter or underscore."
            );
        }
    }

    /**
     * Add synthetic table definitions for ManyToMany pivot tables so they are created by orm:sync.
     *
     * @param list<class-string> $classes FromTable class names
     * @param array<string, TableDefinition> $tables
     */
    private function addPivotTables(array $classes, array &$tables): void
    {
        $classToTable = [];
        foreach ($classes as $className) {
            try {
                $ref = new \ReflectionClass($className);
                $attrs = $ref->getAttributes(FromTable::class);
                if (!empty($attrs)) {
                    /** @var FromTable $ft */
                    $ft = $attrs[0]->newInstance();
                    $classToTable[$className] = $ft->name;
                }
            } catch (\ReflectionException) {
                // skip
            }
        }

        foreach ($tables as $tableName => $table) {
            foreach ($table->getRelations() as $relation) {
                if ($relation->type !== 'many_to_many') {
                    continue;
                }
                $pivotTable = $relation->pivotTable;
                $foreignKey = $relation->foreignKey;
                $relatedKey = $relation->relatedKey;
                $targetClass = $relation->target;
                if ($pivotTable === null || $relatedKey === null || $targetClass === '') {
                    continue;
                }
                if (isset($tables[$pivotTable])) {
                    continue; // built from another declaration (its other side), or a model maps the pivot itself
                }
                $this->assertValidIdentifier($pivotTable, "pivot table '{$pivotTable}'");
                $targetTable = $classToTable[$targetClass] ?? null;
                if ($targetTable === null) {
                    try {
                        /** @var class-string $targetClass */
                        $ref = new \ReflectionClass($targetClass);
                        $attrs = $ref->getAttributes(FromTable::class);
                        if (!empty($attrs)) {
                            $ft = $attrs[0]->newInstance();
                            $targetTable = $ft->name;
                        }
                    } catch (\ReflectionException) {
                        // skip
                    }
                }
                if ($targetTable === null) {
                    continue;
                }
                $pivot = new TableDefinition($pivotTable);
                $intType = $this->resolveIntType();
                $pivot->addColumn(new ColumnDefinition(
                    name: 'id',
                    type: $intType,
                    phpType: 'int',
                    nullable: false,
                    isPrimaryKey: true,
                    pkStrategy: 'auto',
                ));
                $pivot->addColumn(new ColumnDefinition(
                    name: $foreignKey,
                    type: $intType,
                    phpType: 'int',
                    nullable: false,
                ));
                $pivot->addColumn(new ColumnDefinition(
                    name: $relatedKey,
                    type: $intType,
                    phpType: 'int',
                    nullable: false,
                ));
                $pivot->addIndex(new IndexDefinition(
                    columns: [$foreignKey, $relatedKey],
                    unique: true,
                    name: 'uniq_' . $foreignKey . '_' . $relatedKey,
                ));
                $tables[$pivotTable] = $pivot;
            }
        }
    }

    /**
     * Post-process step: build ForeignKeyDefinition objects for all relations
     * that carry a FK column on the owning side.
     *
     * BelongsTo — FK lives on THIS table → generate FK from this table → target.
     * HasMany    — FK lives on the CHILD table → generate FK from target table → this table.
     * OneToOne   — FK lives on the CHILD/related table → same as HasMany.
     * ManyToMany — FK lives on the pivot table → add FKs from pivot to parent and target.
     *
     * @param array<string, TableDefinition> $tables
     */
    private function resolveForeignKeys(array $tables): void
    {
        // Build a map: table name → PK column name (for reference resolution)
        $pkMap = [];
        foreach ($tables as $tableName => $table) {
            $pk = $table->getPrimaryKey();
            if ($pk !== null) {
                $pkMap[$tableName] = $pk->name;
            }
        }

        // Build a map: resource class name → table name
        $classToTable = [];
        foreach ($tables as $tableName => $table) {
            foreach ($table->getRelations() as $relation) {
                $targetClass = $relation->target;
                if ($targetClass === '') {
                    continue;
                }
                if (!isset($classToTable[$targetClass])) {
                    try {
                        /** @var class-string $targetClass */
                        $ref = new \ReflectionClass($targetClass);
                        $attrs = $ref->getAttributes(FromTable::class);
                        if (!empty($attrs)) {
                            /** @var \Semitexa\Orm\Attribute\FromTable $ft */
                            $ft = $attrs[0]->newInstance();
                            $classToTable[$targetClass] = $ft->name;
                        }
                    } catch (\ReflectionException) {
                        // skip
                    }
                }
            }
        }

        foreach ($tables as $tableName => $table) {
            foreach ($table->getRelations() as $relation) {
                $type        = $relation->type;
                $targetClass = $relation->target;
                $foreignKey  = $relation->foreignKey;
                $onDelete    = $relation->onDelete;
                $onUpdate    = $relation->onUpdate;

                $targetTable = $classToTable[$targetClass] ?? null;
                if ($targetTable === null) {
                    continue;
                }
                if (!isset($tables[$targetTable]) && $type !== 'belongs_to') {
                    continue;
                }
                if ($type === 'belongs_to' && !isset($tables[$targetTable])) {
                    continue;
                }

                if ($type === 'belongs_to') {
                    // FK is on THIS table — references the target's PK
                    $referencedPk = $pkMap[$targetTable] ?? 'id';
                    $fkCol = $table->getColumn($foreignKey);
                    $nullable = $fkCol !== null && $fkCol->nullable;
                    $resolvedOnDelete = $onDelete ?? ($nullable ? ForeignKeyAction::SetNull : ForeignKeyAction::Restrict);
                    $resolvedOnUpdate = $onUpdate ?? ($nullable ? ForeignKeyAction::SetNull : ForeignKeyAction::Restrict);

                    $table->addForeignKey(new ForeignKeyDefinition(
                        table: $tableName,
                        column: $foreignKey,
                        referencedTable: $targetTable,
                        referencedColumn: $referencedPk,
                        onDelete: $resolvedOnDelete,
                        onUpdate: $resolvedOnUpdate,
                    ));
                } elseif ($type === 'has_many' || $type === 'one_to_one') {
                    // FK is on the TARGET table — references THIS table's PK
                    $referencedPk = $pkMap[$tableName] ?? 'id';
                    $targetTableDef = $tables[$targetTable] ?? null;
                    if ($targetTableDef === null) {
                        continue;
                    }
                    $fkCol = $targetTableDef->getColumn($foreignKey);
                    $nullable = $fkCol !== null && $fkCol->nullable;
                    $resolvedOnDelete = $onDelete ?? ($nullable ? ForeignKeyAction::SetNull : ForeignKeyAction::Restrict);
                    $resolvedOnUpdate = $onUpdate ?? ($nullable ? ForeignKeyAction::SetNull : ForeignKeyAction::Restrict);

                    $targetTableDef->addForeignKey(new ForeignKeyDefinition(
                        table: $targetTable,
                        column: $foreignKey,
                        referencedTable: $tableName,
                        referencedColumn: $referencedPk,
                        onDelete: $resolvedOnDelete,
                        onUpdate: $resolvedOnUpdate,
                    ));
                } elseif ($type === 'many_to_many') {
                    // FK is on the pivot table: pivot.foreignKey -> this table, pivot.relatedKey -> target table
                    $pivotTable = $relation->pivotTable;
                    $relatedKey = $relation->relatedKey;
                    if ($pivotTable === null || $relatedKey === null) {
                        continue;
                    }
                    $pivotDef = $tables[$pivotTable] ?? null;
                    if ($pivotDef === null) {
                        continue;
                    }
                    $parentPk = $pkMap[$tableName] ?? 'id';
                    $targetPk = $pkMap[$targetTable] ?? 'id';
                    $restrict = ForeignKeyAction::Restrict;
                    $pivotDef->addForeignKey(new ForeignKeyDefinition(
                        table: $pivotTable,
                        column: $foreignKey,
                        referencedTable: $tableName,
                        referencedColumn: $parentPk,
                        onDelete: $onDelete ?? $restrict,
                        onUpdate: $onUpdate ?? $restrict,
                    ));
                    $pivotDef->addForeignKey(new ForeignKeyDefinition(
                        table: $pivotTable,
                        column: $relatedKey,
                        referencedTable: $targetTable,
                        referencedColumn: $targetPk,
                        onDelete: $onDelete ?? $restrict,
                        onUpdate: $onUpdate ?? $restrict,
                    ));
                }
            }
        }
    }

    private function checkDeprecatedUsage(string $columnName, TableDefinition $table): void
    {
        foreach ($table->getIndexes() as $index) {
            if (in_array($columnName, $index->columns, true)) {
                $this->warnings[] = "Deprecated column '{$columnName}' in table '{$table->name}' is used in an index.";
            }
        }

        foreach ($table->getRelations() as $relation) {
            if ($relation->foreignKey === $columnName) {
                $this->warnings[] = "Deprecated column '{$columnName}' in table '{$table->name}' is used in a relation.";
            }
        }
    }

    /**
     * The classes discovery could not inspect are absent from $classes, so a
     * resource among them is absent from the schema (tk-discovery-reports-
     * dropped-classes: orm:sync finished green over one). A class whose own
     * attributes declare #[FromTable] (read from its source, the declaration
     * only) is certainly a resource: an error, unless it names another
     * connection than the one synced. A source that cannot be read is an
     * error too. Any other class is a warning: it may be a resource, and
     * failing every sync on a class that only extends an optional dependency
     * would be a false alarm.
     */
    private function reportUninspected(): void
    {
        $map = $this->classDiscovery()->getClassMap();
        foreach ($this->classDiscovery()->unloadableClasses() as $className => $why) {
            $file = $map[$className] ?? null;
            $source = is_string($file) && is_file($file) ? @file_get_contents($file) : false;
            if ($source === false) {
                // Unread, it may be a resource: a gate that cannot check does not pass.
                $this->errors[] = "Class '{$className}' could not be inspected ({$why}) and its source could not be read; if it is a #[FromTable] resource, its table is missing from the schema.";
                continue;
            }
            $declared = DeclaredClassAttributes::of($source, $className);
            if ($declared !== null && $this->connectionNameFilter !== null && $declared->connection !== null && $declared->connection !== $this->connectionNameFilter) {
                continue; // another connection's class (an unknown one is never another's)
            }
            if ($declared !== null && $declared->fromTable) {
                $this->errors[] = "Class '{$className}' declares #[FromTable] but could not be inspected ({$why}); its table is missing from the schema.";
            } else {
                $this->warnings[] = "Class '{$className}' could not be inspected ({$why}); if it is a #[FromTable] resource, its table is missing from the schema.";
            }
        }
    }

    private function classDiscovery(): ClassDiscovery
    {
        return $this->classDiscovery ??= new ClassDiscovery();
    }

    /**
     * Resolve the default Varchar type for the current driver.
     */
    private function resolveDefaultType(): DatabaseType
    {
        return DialectResolver::forDriver($this->driver)->defaultStringType();
    }

    /**
     * Resolve the Integer type for the current driver.
     */
    private function resolveIntType(): DatabaseType
    {
        return DialectResolver::forDriver($this->driver)->integerType();
    }
}
