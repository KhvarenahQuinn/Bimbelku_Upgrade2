<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->replaceForeignKeys('customer_wallets', [
            'user_id' => ['table' => 'users', 'on_delete' => 'restrict'],
        ]);

        $this->replaceForeignKeys('customer_wallet_transactions', [
            'customer_wallet_id' => ['table' => 'customer_wallets', 'on_delete' => 'restrict'],
            'user_id' => ['table' => 'users', 'on_delete' => 'restrict'],
            'refund_id' => ['table' => 'refunds', 'on_delete' => 'restrict'],
            'order_id' => ['table' => 'orders', 'on_delete' => 'restrict'],
            'actor_id' => ['table' => 'users', 'on_delete' => 'restrict'],
        ]);
    }

    public function down(): void
    {
        $this->replaceForeignKeys('customer_wallet_transactions', [
            'customer_wallet_id' => ['table' => 'customer_wallets', 'on_delete' => 'cascade'],
            'user_id' => ['table' => 'users', 'on_delete' => 'cascade'],
            'refund_id' => ['table' => 'refunds', 'on_delete' => 'set null'],
            'order_id' => ['table' => 'orders', 'on_delete' => 'set null'],
            'actor_id' => ['table' => 'users', 'on_delete' => 'set null'],
        ]);

        $this->replaceForeignKeys('customer_wallets', [
            'user_id' => ['table' => 'users', 'on_delete' => 'cascade'],
        ]);
    }

    /**
     * @param  array<string, array{table: string, on_delete: string}>  $definitions
     */
    private function replaceForeignKeys(string $tableName, array $definitions): void
    {
        if (! Schema::hasTable($tableName)) {
            return;
        }

        $existingForeignKeys = Schema::getForeignKeys($tableName);

        Schema::table($tableName, function (Blueprint $table) use ($tableName, $definitions, $existingForeignKeys): void {
            foreach ($definitions as $column => $target) {
                if (! Schema::hasColumn($tableName, $column)) {
                    continue;
                }

                foreach ($existingForeignKeys as $foreignKey) {
                    $columns = $foreignKey['columns'] ?? [];
                    if ($columns !== [$column]) {
                        continue;
                    }

                    $name = $foreignKey['name'] ?? null;
                    if (is_string($name) && $name !== '') {
                        $table->dropForeign($name);
                    } else {
                        $table->dropForeign([$column]);
                    }
                }
            }
        });

        Schema::table($tableName, function (Blueprint $table) use ($tableName, $definitions): void {
            foreach ($definitions as $column => $target) {
                if (! Schema::hasColumn($tableName, $column)) {
                    continue;
                }

                $foreign = $table->foreign($column)
                    ->references('id')
                    ->on($target['table']);

                if ($target['on_delete'] === 'cascade') {
                    $foreign->cascadeOnDelete();
                } elseif ($target['on_delete'] === 'set null') {
                    $foreign->nullOnDelete();
                } else {
                    $foreign->restrictOnDelete();
                }
            }
        });
    }
};
