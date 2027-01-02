<?php

namespace App\Http\Controllers;

use App\Audit\AuditTrail;
use App\Models\Tenant\School;
use App\Models\Tenant\TranscriptStandardNote;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** E05: observações padrão do histórico, escritas pela Secretaria e marcadas na emissão. */
class TranscriptStandardNoteController extends Controller
{
    public function index(Request $request, string $municipio): View
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $editando = $request->query('editar');

        return view('transcripts.standard-notes', [
            'municipality' => $municipality,
            'notas' => TranscriptStandardNote::query()->orderByDesc('active')->orderBy('position')->orderBy('title')->get(),
            'editando' => is_string($editando) && Str::isUuid($editando) ? TranscriptStandardNote::query()->find($editando) : null,
        ]);
    }

    public function store(Request $request, string $municipio): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $data = $this->validar($request);
        DB::connection('tenant')->transaction(function () use ($data, $request): void {
            $nota = TranscriptStandardNote::query()->create([
                'id' => (string) Str::uuid(), ...$data, 'active' => true,
                'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
            ]);
            app(AuditTrail::class)->record('tenant', 'school_transcript.standard_note.created', TranscriptStandardNote::class, $nota->id,
                null, $nota->only(['title', 'body', 'position', 'active']));
        });

        return redirect()->route('transcripts.standard-notes.index', ['municipio' => $municipality->slug])
            ->with('status', 'Observação padrão cadastrada. Ela aparece na emissão do histórico em todas as escolas.');
    }

    public function update(Request $request, string $municipio, string $nota): RedirectResponse
    {
        $municipality = $request->attributes->get('astuti.municipality');
        Gate::authorize('viewNetworkPanel', [School::class, $municipality]);
        $data = [...$this->validar($request), 'active' => $request->boolean('active')];
        DB::connection('tenant')->transaction(function () use ($data, $request, $nota): void {
            $registro = TranscriptStandardNote::query()->lockForUpdate()->findOrFail($nota);
            $antes = $registro->only(['title', 'body', 'position', 'active']);
            $registro->fill([...$data, 'updated_by' => $request->user()->id])->save();
            $depois = $registro->only(['title', 'body', 'position', 'active']);
            if ($antes !== $depois) {
                app(AuditTrail::class)->record('tenant', 'school_transcript.standard_note.updated', TranscriptStandardNote::class, $registro->id,
                    array_diff_assoc($antes, $depois), array_diff_assoc($depois, $antes));
            }
        });

        return redirect()->route('transcripts.standard-notes.index', ['municipio' => $municipality->slug])
            ->with('status', 'Observação padrão atualizada. As vias já emitidas continuam com o texto de antes.');
    }

    /** @return array{title: string, body: string, position: int} */
    private function validar(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:80'],
            'body' => ['required', 'string', 'min:10', 'max:600'],
            'position' => ['nullable', 'integer', 'min:0', 'max:999'],
        ], [
            'title.required' => 'Dê um nome curto para a observação, por exemplo "Recuperação".',
            'body.required' => 'Escreva o texto que vai no histórico.',
            'body.min' => 'O texto precisa de pelo menos 10 letras.',
            'body.max' => 'O texto cabe em até 600 letras.',
        ]);

        return ['title' => trim($data['title']), 'body' => trim(preg_replace('/\s+/u', ' ', $data['body'])), 'position' => (int) ($data['position'] ?? 0)];
    }
}
