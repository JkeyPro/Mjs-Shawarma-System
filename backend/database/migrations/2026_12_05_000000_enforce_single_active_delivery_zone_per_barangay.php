<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $overlap = DB::table('delivery_zone_barangays')
            ->join(
                'delivery_zones',
                'delivery_zones.id',
                '=',
                'delivery_zone_barangays.delivery_zone_id',
            )
            ->where('delivery_zones.is_active', true)
            ->select('delivery_zone_barangays.barangay_id')
            ->groupBy('delivery_zone_barangays.barangay_id')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($overlap) {
            throw new RuntimeException(
                'Cannot enforce single active delivery-zone coverage: '
                .'barangay '.$overlap->barangay_id.' is already covered by multiple active zones.',
            );
        }

        Schema::create('active_delivery_zone_barangays', function ($table): void {
            $table->foreignId('barangay_id')->primary();
            $table->foreignId('delivery_zone_id');
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['delivery_zone_id', 'barangay_id'])
                ->references(['delivery_zone_id', 'barangay_id'])
                ->on('delivery_zone_barangays')
                ->cascadeOnDelete()
                ->restrictOnUpdate();
        });

        DB::statement(
            'INSERT INTO public.active_delivery_zone_barangays
                (barangay_id, delivery_zone_id)
             SELECT mappings.barangay_id, mappings.delivery_zone_id
             FROM public.delivery_zone_barangays AS mappings
             JOIN public.delivery_zones AS zones
               ON zones.id = mappings.delivery_zone_id
             WHERE zones.is_active'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.sync_active_delivery_zone_barangay(
                requested_zone_id BIGINT,
                requested_barangay_id BIGINT
            )
            RETURNS void
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS $function$
            BEGIN
                INSERT INTO public.active_delivery_zone_barangays (
                    barangay_id,
                    delivery_zone_id
                )
                VALUES (requested_barangay_id, requested_zone_id)
                ON CONFLICT (barangay_id)
                DO UPDATE SET delivery_zone_id = EXCLUDED.delivery_zone_id
                WHERE active_delivery_zone_barangays.delivery_zone_id = EXCLUDED.delivery_zone_id;

                IF NOT FOUND THEN
                    RAISE EXCEPTION
                        'delivery_zone_active_coverage_unique: a barangay may belong to only one active delivery zone'
                        USING ERRCODE = '23505',
                              CONSTRAINT = 'delivery_zone_active_coverage_unique';
                END IF;
            END;
            $function$
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION public.sync_active_delivery_zone_coverage()
            RETURNS trigger
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, public
            AS $function$
            DECLARE
                mapping RECORD;
            BEGIN
                IF TG_TABLE_NAME = 'delivery_zones' THEN
                    IF TG_OP = 'UPDATE' AND NOT NEW.is_active THEN
                        DELETE FROM public.active_delivery_zone_barangays
                         WHERE delivery_zone_id = NEW.id;
                    ELSIF NEW.is_active THEN
                        FOR mapping IN
                            SELECT barangay_id
                            FROM public.delivery_zone_barangays
                            WHERE delivery_zone_id = NEW.id
                            ORDER BY barangay_id
                        LOOP
                            PERFORM public.sync_active_delivery_zone_barangay(
                                NEW.id,
                                mapping.barangay_id
                            );
                        END LOOP;
                    END IF;

                    RETURN NEW;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    DELETE FROM public.active_delivery_zone_barangays
                     WHERE delivery_zone_id = OLD.delivery_zone_id
                       AND barangay_id = OLD.barangay_id;

                    RETURN OLD;
                END IF;

                IF TG_OP = 'UPDATE'
                   AND (
                       OLD.delivery_zone_id IS DISTINCT FROM NEW.delivery_zone_id
                       OR OLD.barangay_id IS DISTINCT FROM NEW.barangay_id
                   ) THEN
                    DELETE FROM public.active_delivery_zone_barangays
                     WHERE delivery_zone_id = OLD.delivery_zone_id
                       AND barangay_id = OLD.barangay_id;
                END IF;

                IF EXISTS (
                    SELECT 1
                    FROM public.delivery_zones
                    WHERE id = NEW.delivery_zone_id
                      AND is_active
                ) THEN
                    PERFORM public.sync_active_delivery_zone_barangay(
                        NEW.delivery_zone_id,
                        NEW.barangay_id
                    );
                END IF;

                RETURN NEW;
            END;
            $function$
            SQL);

        DB::statement(
            'CREATE TRIGGER delivery_zones_active_coverage_sync
             AFTER INSERT OR UPDATE OF is_active ON public.delivery_zones
             FOR EACH ROW
             EXECUTE FUNCTION public.sync_active_delivery_zone_coverage()'
        );
        DB::statement(
            'CREATE TRIGGER delivery_zone_barangays_active_coverage_sync
             AFTER INSERT OR UPDATE OR DELETE ON public.delivery_zone_barangays
             FOR EACH ROW
             EXECUTE FUNCTION public.sync_active_delivery_zone_coverage()'
        );

        DB::statement(
            'GRANT SELECT ON TABLE public.active_delivery_zone_barangays TO shawarma_app'
        );
    }

    public function down(): void
    {
        DB::statement(
            'DROP TRIGGER IF EXISTS delivery_zone_barangays_active_coverage_sync
             ON public.delivery_zone_barangays'
        );
        DB::statement(
            'DROP TRIGGER IF EXISTS delivery_zones_active_coverage_sync
             ON public.delivery_zones'
        );
        DB::statement(
            'DROP FUNCTION IF EXISTS public.sync_active_delivery_zone_coverage()'
        );
        DB::statement(
            'DROP FUNCTION IF EXISTS public.sync_active_delivery_zone_barangay(BIGINT, BIGINT)'
        );

        Schema::dropIfExists('active_delivery_zone_barangays');
    }
};
