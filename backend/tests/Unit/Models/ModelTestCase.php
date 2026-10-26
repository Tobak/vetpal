<?php

namespace Tests\Unit\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Tests\TestCase;

/** Shared checks for the clinic models: string IDs, no timestamps, relations by column. */
abstract class ModelTestCase extends TestCase
{
    protected function assertClinicModel(Model $model, string $table, string $pk): void
    {
        $this->assertSame($table, $model->getTable());
        $this->assertSame($pk, $model->getKeyName());
        $this->assertFalse($model->getIncrementing(), 'IDs are generated strings, not auto-increment');
        $this->assertSame('string', $model->getKeyType());
        $this->assertFalse($model->usesTimestamps());
    }

    protected function assertBelongsTo(Model $model, string $relation, string $related, string $foreignKey): void
    {
        $r = $model->$relation();
        $this->assertInstanceOf(BelongsTo::class, $r);
        $this->assertInstanceOf($related, $r->getRelated());
        $this->assertSame($foreignKey, $r->getForeignKeyName());
    }

    protected function assertHasMany(Model $model, string $relation, string $related, string $foreignKey): void
    {
        $r = $model->$relation();
        $this->assertInstanceOf(HasMany::class, $r);
        $this->assertInstanceOf($related, $r->getRelated());
        $this->assertSame($foreignKey, $r->getForeignKeyName());
    }
}
