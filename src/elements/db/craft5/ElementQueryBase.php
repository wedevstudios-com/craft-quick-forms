<?php

namespace wedevstudios\quickforms\elements\db\craft5;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use InvalidArgumentException;
use wedevstudios\quickforms\elements\db\QueryDeclarations;

/**
 * Element query base for Craft 5 (Yii query builder).
 *
 * @template TElement of \craft\base\ElementInterface
 * @extends ElementQuery<int, TElement>
 */
abstract class ElementQueryBase extends ElementQuery
{
    use QueryDeclarations;

    protected function beforePrepare(): bool
    {
        $table = static::declaredTable();
        $this->joinElementTable($table);

        $select = [];
        foreach ($this->declaredColumns() as $property => $column) {
            $select[$property] = "$table.$column";
        }
        $this->query->select($select);

        foreach ($this->declaredFilters() as [$kind, $column, $value]) {
            if ($value === null) {
                continue;
            }
            $this->subQuery->andWhere(match ($kind) {
                'param' => Db::parseParam($column, $value),
                'paramCi' => Db::parseParam($column, $value, caseInsensitive: true),
                'numeric' => Db::parseNumericParam($column, $value),
                'date' => Db::parseDateParam($column, $value),
                'bool' => Db::parseBooleanParam($column, $value, false),
                default => throw new InvalidArgumentException("Unknown filter kind $kind"),
            });
        }

        foreach ($this->declaredConditions() as $condition) {
            $this->subQuery->andWhere(self::toYii($condition));
        }

        return parent::beforePrepare();
    }

    protected function statusCondition(string $status): mixed
    {
        $condition = $this->declaredStatusCondition($this->declaredStatusName($status));

        return $condition === null ? parent::statusCondition($status) : self::toYii($condition);
    }

    /**
     * @param array<int, mixed> $condition
     * @return array<int|string, mixed>
     */
    private static function toYii(array $condition): array
    {
        $op = $condition[0];

        return match ($op) {
            '=' => [$condition[1] => $condition[2]],
            '<', '<=', '>', '>=' => [$op, $condition[1], $condition[2]],
            'null' => [$condition[1] => null],
            'notNull' => ['not', [$condition[1] => null]],
            'and', 'or' => array_merge([$op], array_map(self::toYii(...), array_slice($condition, 1))),
            'not' => ['not', self::toYii($condition[1])],
            'yii' => $condition[1],
            default => throw new InvalidArgumentException("Unknown condition operator $op"),
        };
    }
}
