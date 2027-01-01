<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Cashiers may correct service/quantity before production starts
     * (UAT-052), so the financial-snapshot guards become stage-aware:
     * item and total updates are allowed only while the order is still
     * received and no item has moved in production. The invoice number
     * stays immutable and deletes stay forbidden at every stage. The
     * application action (UpdateOrderItems) remains the authorization,
     * journal-delta and audit-log boundary.
     */
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_financial_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_financial_snapshot_update
                BEFORE UPDATE ON orders
                WHEN OLD.invoice_no IS NOT NEW.invoice_no
                  OR (
                    (OLD.subtotal IS NOT NEW.subtotal
                      OR OLD.discount IS NOT NEW.discount
                      OR OLD.total IS NOT NEW.total)
                    AND (
                      OLD.status != 'received'
                      OR EXISTS (
                        SELECT 1 FROM order_item_progress
                        WHERE order_id = OLD.id AND status != 'received'
                      )
                    )
                  )
                BEGIN
                    SELECT RAISE(ABORT, 'Order financial snapshots cannot be modified.');
                END;
            SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_update
                BEFORE UPDATE ON order_items
                WHEN OLD.order_id IS NOT NEW.order_id
                  OR NOT EXISTS (
                    SELECT 1 FROM orders
                    WHERE id = OLD.order_id AND status = 'received'
                  )
                  OR EXISTS (
                    SELECT 1 FROM order_item_progress
                    WHERE order_id = OLD.order_id AND status != 'received'
                  )
                BEGIN
                    SELECT RAISE(ABORT, 'Order items cannot be modified.');
                END;
            SQL);

            return;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_financial_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_financial_snapshot_update
                BEFORE UPDATE ON orders
                FOR EACH ROW
                BEGIN
                    IF NOT (OLD.invoice_no <=> NEW.invoice_no)
                        OR (
                            (NOT (OLD.subtotal <=> NEW.subtotal)
                                OR NOT (OLD.discount <=> NEW.discount)
                                OR NOT (OLD.total <=> NEW.total))
                            AND (
                                OLD.status != 'received'
                                OR EXISTS (
                                    SELECT 1 FROM order_item_progress
                                    WHERE order_id = OLD.id AND status != 'received'
                                )
                            )
                        )
                    THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Order financial snapshots cannot be modified.';
                    END IF;
                END
            SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_update
                BEFORE UPDATE ON order_items
                FOR EACH ROW
                BEGIN
                    IF NOT (OLD.order_id <=> NEW.order_id)
                        OR NOT EXISTS (
                            SELECT 1 FROM orders
                            WHERE id = OLD.order_id AND status = 'received'
                        )
                        OR EXISTS (
                            SELECT 1 FROM order_item_progress
                            WHERE order_id = OLD.order_id AND status != 'received'
                        )
                    THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Order items cannot be modified.';
                    END IF;
                END
            SQL);

            return;
        }

        throw new RuntimeException("Order snapshot guards are not implemented for database driver [{$driver}].");
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_financial_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_financial_snapshot_update
                BEFORE UPDATE ON orders
                WHEN OLD.invoice_no IS NOT NEW.invoice_no
                  OR OLD.subtotal IS NOT NEW.subtotal
                  OR OLD.discount IS NOT NEW.discount
                  OR OLD.total IS NOT NEW.total
                BEGIN
                    SELECT RAISE(ABORT, 'Order financial snapshots cannot be modified.');
                END;
            SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_update
                BEFORE UPDATE ON order_items
                BEGIN
                    SELECT RAISE(ABORT, 'Order items cannot be modified.');
                END;
            SQL);

            return;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_financial_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_financial_snapshot_update
                BEFORE UPDATE ON orders
                FOR EACH ROW
                BEGIN
                    IF NOT (OLD.invoice_no <=> NEW.invoice_no)
                        OR NOT (OLD.subtotal <=> NEW.subtotal)
                        OR NOT (OLD.discount <=> NEW.discount)
                        OR NOT (OLD.total <=> NEW.total)
                    THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Order financial snapshots cannot be modified.';
                    END IF;
                END
            SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_update
                BEFORE UPDATE ON order_items
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Order items cannot be modified.'
            SQL);

            return;
        }

        throw new RuntimeException("Order snapshot guards are not implemented for database driver [{$driver}].");
    }
};
