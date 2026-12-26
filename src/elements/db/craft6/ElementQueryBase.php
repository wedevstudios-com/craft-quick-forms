<?php

namespace wedevstudios\quickforms\elements\db\craft6;

use Closure;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\Queries\ElementQuery;
use Illuminate\Contracts\Database\Query\Builder;
use InvalidArgumentException;
use wedevstudios\quickforms\elements\db\QueryDeclarations;
use wedevstudios\quickforms\helpers\Compat;

/**
 * Element query base for Craft 6 (Laravel query builder).
 *
 * @template TElement of \CraftCms\Cms\Element\Contracts\ElementInterface
 * @extends ElementQuery<TElement>
 */
abstract class ElementQueryBase extends ElementQuery
{
    use QueryDeclarations;

    /**
     * @param class-string $elementType
     * @param array<string, mixed> $config
     */
    public function __construct(string $elementType = Element::class, array $config = [])
    {
        $this->table = static::declaredTable();
        parent::__construct($elementType, $config);

        $select = [];
        foreach ($this->declaredColumns() as $property => $column) {
            $select[] = "$this->table.$column as $property";
        }
        $this->query->addSelect($select);

        $this->beforeQuery(static function(self $query): void {
            $query->applyDeclarations();
        });
    }

    private function applyDeclarations(): void
    {
        foreach ($this->declaredFilters() as [$kind, $column, $value]) {
            if ($value === null) {
                continue;
            }
            match ($kind) {
                'param' => $this->whereParam($column, $value),
                'paramCi' => $this->whereParam($column, $value, '=', true),
                'numeric' => $this->whereNumericParam($column, $value),
                'date' => $this->whereDateParam($column, $value),
                'bool' => $this->whereBooleanParam($column, $value, false),
                default => throw new InvalidArgumentException("Unknown filter kind $kind"),
            };
        }

        foreach ($this->declaredConditions() as $condition) {
            self::apply($this, $condition);
        }
    }

    protected function statusCondition(string $status): Closure
    {
        $condition = $this->declaredStatusCondition($this->declaredStatusName($status));
        if ($condition === null) {
            return parent::statusCondition($status);
        }

        return static fn(Builder $query) => self::apply($query, $condition);
    }

    /**
     * @param array<int, mixed> $condition
     */
    private static function apply(mixed $query, array $condition, string $boolean = 'and'): mixed
    {
        $op = $condition[0];

        return match ($op) {
            '=' => is_array($condition[2])
                ? $query->whereIn($condition[1], $condition[2], $boolean)
                : $query->where($condition[1], '=', $condition[2], $boolean),
            '<', '<=', '>', '>=' => $query->where($condition[1], $op, $condition[2], $boolean),
            'null' => $query->whereNull($condition[1], $boolean),
            'notNull' => $query->whereNotNull($condition[1], $boolean),
            'and', 'or' => $query->where(static function($nested) use ($condition, $op): void {
                foreach (array_slice($condition, 1) as $child) {
                    self::apply($nested, $child, $op);
                }
            }, null, null, $boolean),
            'not' => $query->whereNot(static fn($nested) => self::apply($nested, $condition[1]), null, null, $boolean),
            'yii' => $query->whereRaw(...[...Compat::rawCondition($condition[1]), $boolean]),
            default => throw new InvalidArgumentException("Unknown condition operator $op"),
        };
    }
}
