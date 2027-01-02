<?php

namespace App\Documents;

use App\Models\Tenant\School;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\TranscriptStandardNote;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * E05: opções marcadas na emissão do histórico. Quem assina, as observações
 * padrão da Secretaria e se os anos com retenção aparecem na via.
 */
final class TranscriptIssueOptions
{
    public const ROLES = ['director' => 'Direção escolar', 'secretary' => 'Secretaria escolar'];

    /** Vias anteriores à E05 equivalem a emitir sem marcar nada. */
    public const DEFAULTS = ['signers' => ['director' => null, 'secretary' => null], 'standard_note_ids' => [], 'omit_retained' => false];

    public const OMITTED_RETAINED_NOTE = 'Esta via não lista os anos com retenção, por opção da escola na emissão.';

    /** Pessoas ativas da escola que podem assinar, por cargo. */
    public static function signers(School $school): array
    {
        $staff = StaffMember::query()->where('school_id', $school->id)->where('status', 'active')
            ->whereIn('role', array_keys(self::ROLES))->orderBy('full_name')->get(['id', 'full_name', 'role']);

        return collect(self::ROLES)->map(fn (string $title, string $role): Collection => $staff->where('role', $role)->values())->all();
    }

    public static function activeNotes(): Collection
    {
        return TranscriptStandardNote::query()->where('active', true)->orderBy('position')->orderBy('title')->get();
    }

    /**
     * Lê e confere o formulário. Sem escolha, a assinatura segue a regra de
     * antes: o nome só sai quando há uma única pessoa no cargo.
     *
     * @return array{signers: array<string, string|null>, standard_note_ids: list<string>, omit_retained: bool}
     */
    public static function fromRequest(Request $request, School $school): array
    {
        $input = $request->validate([
            'signers' => ['nullable', 'array'],
            'signers.director' => ['nullable', 'string'],
            'signers.secretary' => ['nullable', 'string'],
            'standard_notes' => ['nullable', 'array', 'max:20'],
            'standard_notes.*' => ['uuid'],
            'omit_retained' => ['nullable', 'boolean'],
        ]);
        $signers = [];
        foreach (array_keys(self::ROLES) as $role) {
            $value = $input['signers'][$role] ?? null;
            if ($value === null || $value === '' || $value === 'auto') {
                $signers[$role] = null;

                continue;
            }
            if ($value === 'none') {
                $signers[$role] = 'none';

                continue;
            }
            $ok = StaffMember::query()->whereKey($value)->where('school_id', $school->id)
                ->where('status', 'active')->where('role', $role)->exists();
            if (! $ok) {
                throw ValidationException::withMessages(['signers.'.$role => 'Escolha para a '.mb_strtolower(self::ROLES[$role]).' uma pessoa ativa desta escola.']);
            }
            $signers[$role] = $value;
        }
        $ids = array_values(array_unique(array_map('strtolower', $input['standard_notes'] ?? [])));
        if ($ids !== [] && TranscriptStandardNote::query()->whereIn('id', $ids)->where('active', true)->count() !== count($ids)) {
            throw ValidationException::withMessages(['standard_notes' => 'Uma observação padrão foi desativada. Reabra o formulário.']);
        }

        return ['signers' => $signers, 'standard_note_ids' => $ids, 'omit_retained' => (bool) ($input['omit_retained'] ?? false)];
    }

    /** Textos das observações marcadas, na ordem da lista da Secretaria. */
    public static function noteTexts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return TranscriptStandardNote::query()->whereIn('id', $ids)->orderBy('position')->orderBy('title')->sharedLock()->pluck('body')->all();
    }

    /** Troca o nome de quem assina pela escolha feita na emissão. */
    public static function applySigners(array $institution, array $signers): array
    {
        foreach ($institution['signatories'] as $index => $signatory) {
            $role = array_search($signatory['title'], self::ROLES, true);
            $choice = $role === false ? null : ($signers[$role] ?? null);
            if ($choice === 'none') {
                $institution['signatories'][$index]['name'] = null;
            } elseif ($choice !== null) {
                $institution['signatories'][$index]['name'] = StaffMember::query()->whereKey($choice)->sharedLock()->value('full_name');
            }
        }

        return $institution;
    }

    /** O banco guarda o JSON com as chaves em outra ordem: compara sem a ordem. */
    public static function same(array $a, array $b): bool
    {
        $sort = function (array $value) use (&$sort): array {
            ksort($value);

            return array_map(fn ($item) => is_array($item) ? $sort($item) : $item, $value);
        };

        return $sort($a) === $sort($b);
    }

    public static function retained(array $year): bool
    {
        $result = Str::lower(Str::ascii(trim((string) ($year['result'] ?? ''))));

        return str_starts_with($result, 'retid') || str_starts_with($result, 'reprov');
    }
}
