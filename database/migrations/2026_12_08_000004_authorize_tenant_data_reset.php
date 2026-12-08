<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_reset_authorizations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('executed_by');
            $table->foreign(['executed_by', 'tenant_id'], 'tenant_reset_authorizations_actor_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('users')
                ->restrictOnDelete();
            $table->string('reset_scope', 32);
            $table->timestamp('created_at');

            $table->index(['tenant_id', 'created_at'], 'tenant_reset_authorizations_tenant_created_idx');
        });

        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS payments_prevent_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_delete');

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER payments_prevent_delete
                BEFORE DELETE ON payments
                WHEN NOT EXISTS (
                    SELECT 1
                    FROM tenant_reset_authorizations AS authorizations
                    JOIN orders ON orders.tenant_id = authorizations.tenant_id
                    WHERE orders.id = OLD.order_id
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Payment ledger entries cannot be deleted outside an authorized tenant reset.');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_delete
                BEFORE DELETE ON orders
                WHEN NOT EXISTS (
                    SELECT 1 FROM tenant_reset_authorizations
                    WHERE tenant_id = OLD.tenant_id
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Orders with historical snapshots cannot be deleted outside an authorized tenant reset.');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_delete
                BEFORE DELETE ON order_items
                WHEN NOT EXISTS (
                    SELECT 1 FROM tenant_reset_authorizations
                    WHERE tenant_id = OLD.tenant_id
                )
                BEGIN
                    SELECT RAISE(ABORT, 'Order items cannot be deleted outside an authorized tenant reset.');
                END;
            SQL);

            return;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::unprepared('DROP TRIGGER IF EXISTS payments_prevent_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_delete');

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER payments_prevent_delete
                BEFORE DELETE ON payments
                FOR EACH ROW
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1
                        FROM tenant_reset_authorizations AS authorizations
                        INNER JOIN orders ON orders.tenant_id = authorizations.tenant_id
                        WHERE orders.id = OLD.order_id
                    ) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Payment ledger entries cannot be deleted outside an authorized tenant reset.';
                    END IF;
                END
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_delete
                BEFORE DELETE ON orders
                FOR EACH ROW
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1 FROM tenant_reset_authorizations
                        WHERE tenant_id = OLD.tenant_id
                    ) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Orders with historical snapshots cannot be deleted outside an authorized tenant reset.';
                    END IF;
                END
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_delete
                BEFORE DELETE ON order_items
                FOR EACH ROW
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1 FROM tenant_reset_authorizations
                        WHERE tenant_id = OLD.tenant_id
                    ) THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Order items cannot be deleted outside an authorized tenant reset.';
                    END IF;
                END
            SQL);

            return;
        }

        throw new RuntimeException("Tenant reset authorization triggers are not implemented for database driver [{$driver}].");
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite' || $driver === 'mysql' || $driver === 'mariadb') {
            DB::unprepared('DROP TRIGGER IF EXISTS payments_prevent_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_delete');
        }

        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER payments_prevent_delete
                BEFORE DELETE ON payments
                BEGIN
                    SELECT RAISE(ABORT, 'Payment ledger entries cannot be deleted.');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_delete
                BEFORE DELETE ON orders
                BEGIN
                    SELECT RAISE(ABORT, 'Orders with historical snapshots cannot be deleted.');
                END;
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_delete
                BEFORE DELETE ON order_items
                BEGIN
                    SELECT RAISE(ABORT, 'Order items cannot be deleted.');
                END;
            SQL);
        } elseif ($driver === 'mysql' || $driver === 'mariadb') {
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER payments_prevent_delete
                BEFORE DELETE ON payments
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Payment ledger entries cannot be deleted.'
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_delete
                BEFORE DELETE ON orders
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Orders with historical snapshots cannot be deleted.'
            SQL);

            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_delete
                BEFORE DELETE ON order_items
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Order items cannot be deleted.'
            SQL);
        }

        Schema::dropIfExists('tenant_reset_authorizations');
    }
};
