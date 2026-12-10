<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.order_status_transition_guard()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status
                   AND NOT (
                       (OLD.status = 'pending_payment' AND NEW.status IN ('confirmed', 'cancelled', 'expired'))
                       OR (OLD.status = 'confirmed' AND NEW.status IN ('preparing', 'cancelled'))
                       OR (OLD.status = 'preparing' AND NEW.status = 'ready')
                       OR (OLD.status = 'ready' AND NEW.status IN ('out_for_delivery', 'completed'))
                       OR (OLD.status = 'out_for_delivery' AND NEW.status IN ('completed', 'delivery_failed'))
                       OR (OLD.status = 'delivery_failed' AND NEW.status IN ('ready', 'cancelled'))
                   ) THEN
                    RAISE EXCEPTION 'invalid order status transition'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.order_status_transition_guard()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $function$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status
                   AND NOT (
                       (OLD.status = 'pending_payment' AND NEW.status IN ('confirmed', 'cancelled', 'expired'))
                       OR (OLD.status = 'confirmed' AND NEW.status IN ('preparing', 'cancelled'))
                       OR (OLD.status = 'preparing' AND NEW.status = 'ready')
                       OR (OLD.status = 'ready' AND NEW.status = 'out_for_delivery')
                       OR (OLD.status = 'out_for_delivery' AND NEW.status IN ('completed', 'delivery_failed'))
                       OR (OLD.status = 'delivery_failed' AND NEW.status IN ('ready', 'cancelled'))
                       OR (OLD.status = 'ready' AND NEW.status = 'completed' AND OLD.order_channel = 'pos')
                   ) THEN
                    RAISE EXCEPTION 'invalid order status transition'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);
    }
};
