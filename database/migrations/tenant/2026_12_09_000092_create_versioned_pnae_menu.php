<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
CREATE TABLE pnae_food_genres (
    id uuid PRIMARY KEY,
    name varchar(100) NOT NULL CHECK (char_length(name) BETWEEN 2 AND 100 AND name = btrim(name) AND name !~ '[[:cntrl:]]' AND name ~ '[[:alpha:]]'),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL
);
CREATE UNIQUE INDEX pnae_food_genre_name_unique ON pnae_food_genres(lower(name));
CREATE TABLE pnae_recipe_versions (
    id uuid PRIMARY KEY,
    series_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid REFERENCES pnae_recipe_versions(id) ON DELETE RESTRICT,
    status varchar(12) NOT NULL CHECK (status IN ('draft', 'published')),
    name varchar(120) NOT NULL CHECK (char_length(name) BETWEEN 2 AND 120 AND name = btrim(name) AND name !~ '[[:cntrl:]]'),
    preparation varchar(500) NOT NULL CHECK (char_length(preparation) BETWEEN 3 AND 500 AND preparation = btrim(preparation) AND preparation !~ '[[:cntrl:]]'),
    yield_portions integer NOT NULL CHECK (yield_portions BETWEEN 1 AND 100000),
    ingredients jsonb NOT NULL CHECK (jsonb_typeof(ingredients) = 'array'),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (series_id, revision),
    UNIQUE (previous_version_id),
    CHECK ((revision = 1 AND id = series_id AND previous_version_id IS NULL AND status = 'draft')
        OR (revision > 1 AND id <> series_id AND previous_version_id IS NOT NULL))
);
CREATE TABLE pnae_menu_versions (
    id uuid PRIMARY KEY,
    series_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    previous_version_id uuid REFERENCES pnae_menu_versions(id) ON DELETE RESTRICT,
    status varchar(12) NOT NULL CHECK (status IN ('draft', 'published')),
    school_year_id uuid NOT NULL REFERENCES school_years(id) ON DELETE RESTRICT,
    category_code smallint NOT NULL CHECK (category_code BETWEEN 1 AND 6),
    valid_from date NOT NULL CHECK (isfinite(valid_from)),
    valid_until date NOT NULL CHECK (isfinite(valid_until)),
    slots jsonb NOT NULL CHECK (jsonb_typeof(slots) = 'array'),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (series_id, revision),
    UNIQUE (previous_version_id),
    CHECK (valid_until > valid_from AND valid_until - valid_from <= 366),
    CHECK ((revision = 1 AND id = series_id AND previous_version_id IS NULL AND status = 'draft')
        OR (revision > 1 AND id <> series_id AND previous_version_id IS NOT NULL))
);
CREATE INDEX pnae_menu_period ON pnae_menu_versions(school_year_id, category_code, valid_from, valid_until) WHERE status = 'published';
CREATE TABLE pnae_menu_exceptions (
    id uuid PRIMARY KEY,
    school_id uuid NOT NULL REFERENCES schools(id) ON DELETE RESTRICT,
    menu_version_id uuid NOT NULL REFERENCES pnae_menu_versions(id) ON DELETE RESTRICT,
    service_on date NOT NULL CHECK (isfinite(service_on)),
    meal_code smallint NOT NULL CHECK (meal_code BETWEEN 1 AND 4),
    position smallint NOT NULL CHECK (position BETWEEN 1 AND 12),
    replacement_recipe_id uuid NOT NULL REFERENCES pnae_recipe_versions(id) ON DELETE RESTRICT,
    reason_code smallint NOT NULL CHECK (reason_code BETWEEN 1 AND 4),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (school_id, menu_version_id, service_on, meal_code, position)
);
CREATE TABLE pnae_menu_served_versions (
    id uuid PRIMARY KEY,
    school_id uuid NOT NULL REFERENCES schools(id) ON DELETE RESTRICT,
    menu_version_id uuid NOT NULL REFERENCES pnae_menu_versions(id) ON DELETE RESTRICT,
    service_on date NOT NULL CHECK (isfinite(service_on)),
    meal_code smallint NOT NULL CHECK (meal_code BETWEEN 1 AND 4),
    served_recipes jsonb NOT NULL CHECK (jsonb_typeof(served_recipes) = 'array'),
    recorded_by uuid NOT NULL,
    recorded_at timestamptz NOT NULL,
    UNIQUE (school_id, menu_version_id, service_on, meal_code)
);
COMMENT ON COLUMN pnae_menu_versions.category_code IS '1 creche regular; 2 pré-escola regular; 3 fundamental iniciais regular; 4 fundamental finais regular; 5 EJA fundamental; 6 AEE complementar. Sem inferência de elegibilidade.';
COMMENT ON COLUMN pnae_menu_exceptions.reason_code IS '1 indisponibilidade do gênero; 2 qualidade inadequada; 3 contingência de preparo; 4 adequação técnica coletiva.';

-- Toda versão tem conteúdo fechado no próprio INSERT; nem rascunhos
-- recebem UPDATE. Publicar é inserir nova versão com o mesmo conteúdo.
CREATE FUNCTION protect_pnae_menu_fact() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    prior record;
    previous_publication record;
    school_year record;
    menu record;
    ingredient jsonb;
    slot jsonb;
    recipe jsonb;
    selected_slot jsonb;
    snapshot jsonb;
    keys_count integer;
    slot_day date;
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'Fatos do cardápio são imutáveis.' USING ERRCODE = '23514';
    END IF;
    PERFORM pg_advisory_xact_lock(5786634335826214914);
    PERFORM pg_advisory_xact_lock(5567942641292673025);
    -- A autoridade de plataforma e o 2FA são verificados pelo serviço.
    -- A atribuição RT no tenant é conferida pelo serviço sob as mesmas travas.
    NEW.recorded_at := clock_timestamp();
    IF TG_TABLE_NAME = 'pnae_food_genres' THEN
        RETURN NEW;
    END IF;
    IF TG_TABLE_NAME = 'pnae_recipe_versions' THEN
        SELECT * INTO prior FROM pnae_recipe_versions WHERE series_id = NEW.series_id ORDER BY revision DESC LIMIT 1;
        IF NEW.revision = 1 THEN
            IF prior.id IS NOT NULL THEN
                RAISE EXCEPTION 'Série de ficha já existente.' USING ERRCODE = '23514';
            END IF;
        ELSIF prior.id IS NULL OR NEW.previous_version_id IS DISTINCT FROM prior.id
            OR NEW.revision::bigint <> prior.revision::bigint + 1 THEN
            RAISE EXCEPTION 'Versão de ficha desatualizada.' USING ERRCODE = '23514';
        END IF;
        IF NEW.status = 'published' AND (prior.status IS DISTINCT FROM 'draft'
            OR NEW.name IS DISTINCT FROM prior.name OR NEW.preparation IS DISTINCT FROM prior.preparation
            OR NEW.yield_portions IS DISTINCT FROM prior.yield_portions OR NEW.ingredients IS DISTINCT FROM prior.ingredients) THEN
            RAISE EXCEPTION 'Publicação exige conteúdo integral do rascunho.' USING ERRCODE = '23514';
        END IF;
        IF jsonb_typeof(NEW.ingredients) IS DISTINCT FROM 'array' OR jsonb_array_length(NEW.ingredients) NOT BETWEEN 1 AND 80 THEN
            RAISE EXCEPTION 'Lista de ingredientes inválida.' USING ERRCODE = '23514';
        END IF;
        FOR ingredient IN SELECT value FROM jsonb_array_elements(NEW.ingredients) LOOP
            IF jsonb_typeof(ingredient) IS DISTINCT FROM 'object' THEN
                RAISE EXCEPTION 'Ingrediente inválido.' USING ERRCODE = '23514';
            END IF;
            SELECT count(*) INTO keys_count FROM jsonb_object_keys(ingredient);
            IF keys_count <> 3 OR NOT (ingredient ?& ARRAY['genre_id', 'unit', 'per_capita'])
                OR jsonb_typeof(ingredient->'genre_id') IS DISTINCT FROM 'string'
                OR jsonb_typeof(ingredient->'unit') IS DISTINCT FROM 'string'
                OR ingredient->>'unit' NOT IN ('g', 'ml')
                OR jsonb_typeof(ingredient->'per_capita') IS DISTINCT FROM 'number'
                OR (ingredient->>'per_capita') !~ '^[0-9]{1,5}(\.[0-9]{1,3})?$'
                OR (ingredient->>'per_capita')::numeric <= 0 OR (ingredient->>'per_capita')::numeric > 10000
                OR NOT EXISTS (SELECT 1 FROM pnae_food_genres WHERE id::text = ingredient->>'genre_id') THEN
                RAISE EXCEPTION 'Ingrediente fora do catálogo ou quantidade inválida.' USING ERRCODE = '23514';
            END IF;
        END LOOP;
        IF (SELECT count(DISTINCT value->>'genre_id') FROM jsonb_array_elements(NEW.ingredients)) <> jsonb_array_length(NEW.ingredients) THEN
            RAISE EXCEPTION 'Gênero duplicado.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    IF TG_TABLE_NAME = 'pnae_menu_versions' THEN
        SELECT id, status, start_date, end_date, deleted_at INTO school_year FROM school_years WHERE id = NEW.school_year_id FOR SHARE;
        IF school_year.id IS NULL OR school_year.deleted_at IS NOT NULL OR school_year.status = 'completed'
            OR NEW.valid_from < school_year.start_date OR NEW.valid_until > school_year.end_date + 1 THEN
            RAISE EXCEPTION 'Período fora do ano letivo.' USING ERRCODE = '23514';
        END IF;
        SELECT * INTO prior FROM pnae_menu_versions WHERE series_id = NEW.series_id ORDER BY revision DESC LIMIT 1;
        IF NEW.revision = 1 THEN
            IF prior.id IS NOT NULL THEN
                RAISE EXCEPTION 'Série de cardápio já existente.' USING ERRCODE = '23514';
            END IF;
        ELSIF prior.id IS NULL OR NEW.previous_version_id IS DISTINCT FROM prior.id
            OR NEW.revision::bigint <> prior.revision::bigint + 1
            OR NEW.school_year_id IS DISTINCT FROM prior.school_year_id OR NEW.category_code IS DISTINCT FROM prior.category_code
            OR NEW.valid_until IS DISTINCT FROM prior.valid_until THEN
            RAISE EXCEPTION 'Versão de cardápio ou escopo divergente.' USING ERRCODE = '23514';
        END IF;
        IF NEW.status = 'published' AND (prior.status IS DISTINCT FROM 'draft'
            OR NEW.valid_from IS DISTINCT FROM prior.valid_from OR NEW.slots IS DISTINCT FROM prior.slots) THEN
            RAISE EXCEPTION 'Publicação exige conteúdo integral do rascunho.' USING ERRCODE = '23514';
        END IF;
        IF jsonb_typeof(NEW.slots) IS DISTINCT FROM 'array' OR jsonb_array_length(NEW.slots) NOT BETWEEN 1 AND 1464 THEN
            RAISE EXCEPTION 'Lista de refeições inválida.' USING ERRCODE = '23514';
        END IF;
        FOR slot IN SELECT value FROM jsonb_array_elements(NEW.slots) LOOP
            IF jsonb_typeof(slot) IS DISTINCT FROM 'object' THEN
                RAISE EXCEPTION 'Refeição inválida.' USING ERRCODE = '23514';
            END IF;
            SELECT count(*) INTO keys_count FROM jsonb_object_keys(slot);
            IF keys_count <> 3 OR NOT (slot ?& ARRAY['day', 'meal', 'recipes'])
                OR jsonb_typeof(slot->'day') IS DISTINCT FROM 'string' OR (slot->>'day') !~ '^[0-9]{4}-[0-9]{2}-[0-9]{2}$'
                OR jsonb_typeof(slot->'meal') IS DISTINCT FROM 'number' OR (slot->>'meal') !~ '^[1-4]$'
                OR jsonb_typeof(slot->'recipes') IS DISTINCT FROM 'array' THEN
                RAISE EXCEPTION 'Refeição inválida.' USING ERRCODE = '23514';
            END IF;
            slot_day := (slot->>'day')::date;
            IF slot_day < NEW.valid_from OR slot_day >= NEW.valid_until OR jsonb_array_length(slot->'recipes') NOT BETWEEN 1 AND 12 THEN
                RAISE EXCEPTION 'Refeição fora do período ou sem preparações.' USING ERRCODE = '23514';
            END IF;
            FOR recipe IN SELECT value FROM jsonb_array_elements(slot->'recipes') LOOP
                IF jsonb_typeof(recipe) IS DISTINCT FROM 'string'
                    OR NOT EXISTS (SELECT 1 FROM pnae_recipe_versions WHERE id::text = recipe #>> '{}' AND status = 'published') THEN
                    RAISE EXCEPTION 'Preparação exige ficha técnica publicada.' USING ERRCODE = '23514';
                END IF;
            END LOOP;
        END LOOP;
        IF (SELECT count(DISTINCT (value->>'day', value->>'meal')) FROM jsonb_array_elements(NEW.slots)) <> jsonb_array_length(NEW.slots) THEN
            RAISE EXCEPTION 'Refeição duplicada.' USING ERRCODE = '23514';
        END IF;
        IF NEW.status = 'published' THEN
            SELECT * INTO previous_publication FROM pnae_menu_versions WHERE series_id = NEW.series_id AND status = 'published' ORDER BY revision DESC LIMIT 1;
            IF EXISTS (SELECT 1 FROM pnae_menu_versions v WHERE v.school_year_id = NEW.school_year_id
                AND v.category_code = NEW.category_code AND v.status = 'published' AND v.series_id <> NEW.series_id
                AND v.valid_from < NEW.valid_until AND v.valid_until > NEW.valid_from) THEN
                RAISE EXCEPTION 'Período central sobreposto.' USING ERRCODE = '23514';
            END IF;
            IF previous_publication.id IS NOT NULL AND (NEW.valid_from <= previous_publication.valid_from
                OR EXISTS (SELECT 1 FROM pnae_menu_exceptions x JOIN pnae_menu_versions v ON v.id = x.menu_version_id
                    WHERE v.series_id = NEW.series_id AND x.service_on >= NEW.valid_from)
                OR EXISTS (SELECT 1 FROM pnae_menu_served_versions x JOIN pnae_menu_versions v ON v.id = x.menu_version_id
                    WHERE v.series_id = NEW.series_id AND x.service_on >= NEW.valid_from)) THEN
                RAISE EXCEPTION 'Substituição afetaria período ou fatos preservados.' USING ERRCODE = '23514';
            END IF;
        END IF;
        RETURN NEW;
    END IF;
    -- Exceção/versão servida sempre apontam para publicação efetiva no dia,
    -- nunca para rascunho nem para versão substituída naquele recorte.
    SELECT * INTO menu FROM pnae_menu_versions WHERE id = NEW.menu_version_id AND status = 'published';
    IF menu.id IS NULL OR NEW.service_on < menu.valid_from OR NEW.service_on >= menu.valid_until
        OR EXISTS (SELECT 1 FROM pnae_menu_versions v WHERE v.series_id = menu.series_id AND v.status = 'published'
            AND v.revision > menu.revision AND v.valid_from <= NEW.service_on)
        OR NOT EXISTS (SELECT 1 FROM schools WHERE id = NEW.school_id AND status = 'active' AND deleted_at IS NULL) THEN
        RAISE EXCEPTION 'Versão central ou escola indisponível no dia.' USING ERRCODE = '23514';
    END IF;
    SELECT value INTO selected_slot FROM jsonb_array_elements(menu.slots)
        WHERE value->>'day' = NEW.service_on::text AND (value->>'meal')::integer = NEW.meal_code;
    IF selected_slot IS NULL THEN
        RAISE EXCEPTION 'Refeição sem oferta central.' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = 'pnae_menu_exceptions' THEN
        IF NEW.position > jsonb_array_length(selected_slot->'recipes')
            OR NOT EXISTS (SELECT 1 FROM pnae_recipe_versions WHERE id = NEW.replacement_recipe_id AND status = 'published')
            OR (selected_slot->'recipes'->>(NEW.position - 1)) = NEW.replacement_recipe_id::text
            OR EXISTS (SELECT 1 FROM pnae_menu_served_versions WHERE school_id = NEW.school_id
                AND menu_version_id = menu.id AND service_on = NEW.service_on AND meal_code = NEW.meal_code) THEN
            RAISE EXCEPTION 'Substituição local incompatível ou refeição já confirmada.' USING ERRCODE = '23514';
        END IF;
        RETURN NEW;
    END IF;
    SELECT jsonb_agg(jsonb_build_object('position', p.ordinality, 'recipe_id', COALESCE(x.replacement_recipe_id::text, p.value #>> '{}'),
        'exception_id', x.id) ORDER BY p.ordinality) INTO snapshot
    FROM jsonb_array_elements(selected_slot->'recipes') WITH ORDINALITY p(value, ordinality)
    LEFT JOIN pnae_menu_exceptions x ON x.school_id = NEW.school_id AND x.menu_version_id = menu.id
        AND x.service_on = NEW.service_on AND x.meal_code = NEW.meal_code AND x.position = p.ordinality;
    NEW.served_recipes := snapshot;
    RETURN NEW;
END;
$$;

CREATE TRIGGER pnae_food_genres_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_food_genres FOR EACH ROW EXECUTE FUNCTION protect_pnae_menu_fact();
CREATE TRIGGER pnae_recipe_versions_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_recipe_versions FOR EACH ROW EXECUTE FUNCTION protect_pnae_menu_fact();
CREATE TRIGGER pnae_menu_versions_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_menu_versions FOR EACH ROW EXECUTE FUNCTION protect_pnae_menu_fact();
CREATE TRIGGER pnae_menu_exceptions_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_menu_exceptions FOR EACH ROW EXECUTE FUNCTION protect_pnae_menu_fact();
CREATE TRIGGER pnae_menu_served_versions_protect BEFORE INSERT OR UPDATE OR DELETE ON pnae_menu_served_versions FOR EACH ROW EXECUTE FUNCTION protect_pnae_menu_fact();

REVOKE ALL ON TABLE pnae_food_genres FROM PUBLIC;
REVOKE INSERT (id, name, recorded_by, recorded_at), UPDATE (id, name, recorded_by, recorded_at) ON pnae_food_genres FROM PUBLIC;
REVOKE ALL ON TABLE pnae_recipe_versions FROM PUBLIC;
REVOKE INSERT (id, series_id, revision, previous_version_id, status, name, preparation, yield_portions, ingredients, recorded_by, recorded_at), UPDATE (id, series_id, revision, previous_version_id, status, name, preparation, yield_portions, ingredients, recorded_by, recorded_at) ON pnae_recipe_versions FROM PUBLIC;
REVOKE ALL ON TABLE pnae_menu_versions FROM PUBLIC;
REVOKE INSERT (id, series_id, revision, previous_version_id, status, school_year_id, category_code, valid_from, valid_until, slots, recorded_by, recorded_at), UPDATE (id, series_id, revision, previous_version_id, status, school_year_id, category_code, valid_from, valid_until, slots, recorded_by, recorded_at) ON pnae_menu_versions FROM PUBLIC;
REVOKE ALL ON TABLE pnae_menu_exceptions FROM PUBLIC;
REVOKE INSERT (id, school_id, menu_version_id, service_on, meal_code, position, replacement_recipe_id, reason_code, recorded_by, recorded_at), UPDATE (id, school_id, menu_version_id, service_on, meal_code, position, replacement_recipe_id, reason_code, recorded_by, recorded_at) ON pnae_menu_exceptions FROM PUBLIC;
REVOKE ALL ON TABLE pnae_menu_served_versions FROM PUBLIC;
REVOKE INSERT (id, school_id, menu_version_id, service_on, meal_code, recorded_by, recorded_at, served_recipes), UPDATE (id, school_id, menu_version_id, service_on, meal_code, recorded_by, recorded_at, served_recipes) ON pnae_menu_served_versions FROM PUBLIC;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'astuti_aplicacao') THEN
        REVOKE ALL ON TABLE pnae_food_genres FROM astuti_aplicacao;
        REVOKE INSERT (id, name, recorded_by, recorded_at), UPDATE (id, name, recorded_by, recorded_at) ON pnae_food_genres FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, name, recorded_by) ON pnae_food_genres TO astuti_aplicacao;
        REVOKE ALL ON TABLE pnae_recipe_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, series_id, revision, previous_version_id, status, name, preparation, yield_portions, ingredients, recorded_by, recorded_at), UPDATE (id, series_id, revision, previous_version_id, status, name, preparation, yield_portions, ingredients, recorded_by, recorded_at) ON pnae_recipe_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, series_id, revision, previous_version_id, status, name, preparation, yield_portions, ingredients, recorded_by) ON pnae_recipe_versions TO astuti_aplicacao;
        REVOKE ALL ON TABLE pnae_menu_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, series_id, revision, previous_version_id, status, school_year_id, category_code, valid_from, valid_until, slots, recorded_by, recorded_at), UPDATE (id, series_id, revision, previous_version_id, status, school_year_id, category_code, valid_from, valid_until, slots, recorded_by, recorded_at) ON pnae_menu_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, series_id, revision, previous_version_id, status, school_year_id, category_code, valid_from, valid_until, slots, recorded_by) ON pnae_menu_versions TO astuti_aplicacao;
        REVOKE ALL ON TABLE pnae_menu_exceptions FROM astuti_aplicacao;
        REVOKE INSERT (id, school_id, menu_version_id, service_on, meal_code, position, replacement_recipe_id, reason_code, recorded_by, recorded_at), UPDATE (id, school_id, menu_version_id, service_on, meal_code, position, replacement_recipe_id, reason_code, recorded_by, recorded_at) ON pnae_menu_exceptions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, school_id, menu_version_id, service_on, meal_code, position, replacement_recipe_id, reason_code, recorded_by) ON pnae_menu_exceptions TO astuti_aplicacao;
        REVOKE ALL ON TABLE pnae_menu_served_versions FROM astuti_aplicacao;
        REVOKE INSERT (id, school_id, menu_version_id, service_on, meal_code, recorded_by, recorded_at, served_recipes), UPDATE (id, school_id, menu_version_id, service_on, meal_code, recorded_by, recorded_at, served_recipes) ON pnae_menu_served_versions FROM astuti_aplicacao;
        GRANT SELECT, INSERT (id, school_id, menu_version_id, service_on, meal_code, recorded_by) ON pnae_menu_served_versions TO astuti_aplicacao;
    END IF;
END;
$$;
SQL);
    }

    public function down(): void
    {
        DB::connection('tenant')->unprepared(<<<'SQL'
LOCK TABLE pnae_menu_served_versions, pnae_menu_exceptions, pnae_menu_versions, pnae_recipe_versions, pnae_food_genres IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pnae_food_genres)
        OR EXISTS (SELECT 1 FROM pnae_recipe_versions)
        OR EXISTS (SELECT 1 FROM pnae_menu_versions)
        OR EXISTS (SELECT 1 FROM pnae_menu_exceptions)
        OR EXISTS (SELECT 1 FROM pnae_menu_served_versions) THEN
        RAISE EXCEPTION 'Cardápio versionado existente: preserve os dados antes de reverter a 000092.' USING ERRCODE = '23514';
    END IF;
END;
$$;
DROP TABLE pnae_menu_served_versions;
DROP TABLE pnae_menu_exceptions;
DROP TABLE pnae_menu_versions;
DROP TABLE pnae_recipe_versions;
DROP TABLE pnae_food_genres;
DROP FUNCTION protect_pnae_menu_fact();
SQL);
    }
};
