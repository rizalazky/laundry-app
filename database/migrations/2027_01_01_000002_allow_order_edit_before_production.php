<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Cashiers may correct service/quantity before production starts
     * (UAT-052), so the financial-snapshot guards become stage-aware for
     * exactly the columns an edit recalculates (subtotal, discount,
     * membership_discount, promo_discount, total and the item lines):
     * updates are allowed only while the order is still received and no
     * item has moved in production. Every other snapshot column (invoice
     * number, manual discount, membership/promo identity and percentage
     * snapshots) stays immutable at every stage, and deletes stay
     * forbidden. The application action (UpdateOrderItems) remains the
     * authorization, journal-delta and audit-log boundary.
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
                  OR OLD.manual_discount IS NOT NEW.manual_discount
                  OR OLD.customer_membership_id IS NOT NEW.customer_membership_id
                  OR OLD.member_tier_id IS NOT NEW.member_tier_id
                  OR OLD.member_tier_name_snapshot IS NOT NEW.member_tier_name_snapshot
                  OR OLD.membership_discount_percent_snapshot IS NOT NEW.membership_discount_percent_snapshot
                  OR (
                    (OLD.subtotal IS NOT NEW.subtotal
                      OR OLD.discount IS NOT NEW.discount
                      OR OLD.membership_discount IS NOT NEW.membership_discount
                      OR OLD.promo_discount IS NOT NEW.promo_discount
                      OR OLD.total IS NOT NEW.total)
                    AND (
                      OLD.status != 'received'
                      OR NEW.status != 'received'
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

            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_promotion_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_promotion_snapshot_update
                BEFORE UPDATE ON orders
                WHEN OLD.promo_id IS NOT NEW.promo_id
                  OR OLD.voucher_id IS NOT NEW.voucher_id
                  OR OLD.promo_name_snapshot IS NOT NEW.promo_name_snapshot
                  OR OLD.voucher_code_snapshot IS NOT NEW.voucher_code_snapshot
                  OR (
                    OLD.promo_discount IS NOT NEW.promo_discount
                    AND (
                      OLD.status != 'received'
                      OR NEW.status != 'received'
                      OR EXISTS (
                        SELECT 1 FROM order_item_progress
                        WHERE order_id = OLD.id AND status != 'received'
                      )
                    )
                  )
                BEGIN
                    SELECT RAISE(ABORT, 'Order promotion snapshots cannot be modified.');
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
                        OR NOT (OLD.manual_discount <=> NEW.manual_discount)
                        OR NOT (OLD.customer_membership_id <=> NEW.customer_membership_id)
                        OR NOT (OLD.member_tier_id <=> NEW.member_tier_id)
                        OR NOT (OLD.member_tier_name_snapshot <=> NEW.member_tier_name_snapshot)
                        OR NOT (OLD.membership_discount_percent_snapshot <=> NEW.membership_discount_percent_snapshot)
                        OR (
                            (NOT (OLD.subtotal <=> NEW.subtotal)
                                OR NOT (OLD.discount <=> NEW.discount)
                                OR NOT (OLD.membership_discount <=> NEW.membership_discount)
                                OR NOT (OLD.promo_discount <=> NEW.promo_discount)
                                OR NOT (OLD.total <=> NEW.total))
                            AND (
                                OLD.status != 'received'
                                OR NEW.status != 'received'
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

            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_promotion_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_promotion_snapshot_update
                BEFORE UPDATE ON orders
                FOR EACH ROW
                BEGIN
                    IF NOT (OLD.promo_id <=> NEW.promo_id)
                        OR NOT (OLD.voucher_id <=> NEW.voucher_id)
                        OR NOT (OLD.promo_name_snapshot <=> NEW.promo_name_snapshot)
                        OR NOT (OLD.voucher_code_snapshot <=> NEW.voucher_code_snapshot)
                        OR (
                            NOT (OLD.promo_discount <=> NEW.promo_discount)
                            AND (
                                OLD.status != 'received'
                                OR NEW.status != 'received'
                                OR EXISTS (
                                    SELECT 1 FROM order_item_progress
                                    WHERE order_id = OLD.id AND status != 'received'
                                )
                            )
                        )
                    THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Order promotion snapshots cannot be modified.';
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
                  OR OLD.manual_discount IS NOT NEW.manual_discount
                  OR OLD.customer_membership_id IS NOT NEW.customer_membership_id
                  OR OLD.member_tier_id IS NOT NEW.member_tier_id
                  OR OLD.member_tier_name_snapshot IS NOT NEW.member_tier_name_snapshot
                  OR OLD.membership_discount_percent_snapshot IS NOT NEW.membership_discount_percent_snapshot
                  OR OLD.membership_discount IS NOT NEW.membership_discount
                  OR OLD.promo_discount IS NOT NEW.promo_discount
                  OR OLD.total IS NOT NEW.total
                BEGIN
                    SELECT RAISE(ABORT, 'Order financial snapshots cannot be modified.');
                END;
            SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_promotion_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_promotion_snapshot_update
                BEFORE UPDATE ON orders
                WHEN OLD.promo_id IS NOT NEW.promo_id
                  OR OLD.voucher_id IS NOT NEW.voucher_id
                  OR OLD.promo_name_snapshot IS NOT NEW.promo_name_snapshot
                  OR OLD.voucher_code_snapshot IS NOT NEW.voucher_code_snapshot
                  OR OLD.promo_discount IS NOT NEW.promo_discount
                BEGIN
                    SELECT RAISE(ABORT, 'Order promotion snapshots cannot be modified.');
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
                        OR NOT (OLD.manual_discount <=> NEW.manual_discount)
                        OR NOT (OLD.customer_membership_id <=> NEW.customer_membership_id)
                        OR NOT (OLD.member_tier_id <=> NEW.member_tier_id)
                        OR NOT (OLD.member_tier_name_snapshot <=> NEW.member_tier_name_snapshot)
                        OR NOT (OLD.membership_discount_percent_snapshot <=> NEW.membership_discount_percent_snapshot)
                        OR NOT (OLD.membership_discount <=> NEW.membership_discount)
                        OR NOT (OLD.promo_discount <=> NEW.promo_discount)
                        OR NOT (OLD.total <=> NEW.total)
                    THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Order financial snapshots cannot be modified.';
                    END IF;
                END
            SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS orders_prevent_promotion_snapshot_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER orders_prevent_promotion_snapshot_update
                BEFORE UPDATE ON orders
                FOR EACH ROW
                BEGIN
                    IF NOT (OLD.promo_id <=> NEW.promo_id)
                        OR NOT (OLD.voucher_id <=> NEW.voucher_id)
                        OR NOT (OLD.promo_name_snapshot <=> NEW.promo_name_snapshot)
                        OR NOT (OLD.voucher_code_snapshot <=> NEW.voucher_code_snapshot)
                        OR NOT (OLD.promo_discount <=> NEW.promo_discount)
                    THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'Order promotion snapshots cannot be modified.';
                    END IF;
                END
            SQL);

            DB::unprepared('DROP TRIGGER IF EXISTS order_items_prevent_update');
            DB::unprepared(<<<'SQL'
                CREATE TRIGGER order_items_prevent_update
                BEFORE UPDATE ON order_items
                FOR EACH ROW
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Order items cannot be modified.';
            SQL);

            return;
        }

        throw new RuntimeException("Order snapshot guards are not implemented for database driver [{$driver}].");
    }
};
