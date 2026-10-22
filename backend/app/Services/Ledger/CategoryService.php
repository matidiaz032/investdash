<?php

namespace App\Services\Ledger;

use App\Models\Category;
use App\Models\KindRule;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Alta, renombre, baja y fusión de categorías. */
final class CategoryService
{
    public function create(string $name): Category
    {
        $name = $this->name($name);
        if (Category::query()->where('name', $name)->exists()) {
            throw new InvalidArgumentException("Ya existe la categoría '{$name}'.");
        }

        return Category::query()->create(['name' => $name]);
    }

    public function rename(Category $c, string $name): Category
    {
        $name = $this->name($name);
        if (Category::query()->where('name', $name)->where('id', '!=', $c->id)->exists()) {
            throw new InvalidArgumentException("Ya existe la categoría '{$name}': usá \"fusionar\" para juntarlas.");
        }
        $c->update(['name' => $name]);

        return $c;
    }

    /** Solo se borra una categoría sin movimientos (sus reglas se van con ella). */
    public function delete(Category $c): void
    {
        $n = Transaction::query()->where('category_id', $c->id)->count();
        if ($n > 0) {
            throw new InvalidArgumentException("La categoría '{$c->name}' tiene {$n} movimientos: fusionala con otra o movelos antes de borrarla.");
        }
        $c->delete();
    }

    /**
     * Pasa todos los movimientos de $from a $into y borra $from. Las reglas de $from que $into no tenga se
     * conservan (mismo concepto); si ambas tienen regla para el mismo concepto, gana la de $into.
     *
     * @return int cantidad de movimientos movidos
     */
    public function merge(Category $from, Category $into): int
    {
        if ($from->id === $into->id) {
            throw new InvalidArgumentException('No se puede fusionar una categoría consigo misma.');
        }

        return DB::transaction(function () use ($from, $into) {
            $moved = Transaction::query()->where('category_id', $from->id)->update(['category_id' => $into->id]);

            $have = KindRule::query()->where('category_id', $into->id)->pluck('concept_key')->all();
            KindRule::query()->where('category_id', $from->id)->whereNotIn('concept_key', $have)->update(['category_id' => $into->id]);

            $from->delete();           // las reglas que quedaron en $from se borran en cascada

            return $moved;
        });
    }

    private function name(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw new InvalidArgumentException('El nombre debe tener entre 1 y 80 caracteres.');
        }

        return $name;
    }
}
