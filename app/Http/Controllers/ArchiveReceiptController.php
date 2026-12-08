<?php

namespace App\Http\Controllers;

use App\Archive\FalhaDeRecebimento;
use App\Archive\LimitesDoAcervo;
use App\Archive\RecebimentoDeOriginal;
use App\Support\UploadLimit;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ArchiveReceiptController extends Controller
{
    public function create(Request $request, string $municipio, string $escola, string $aluno, RecebimentoDeOriginal $recebimento): Response
    {
        [$municipality, $school, $student] = $recebimento->escopo($request, $escola, $aluno);
        $id = $request->query('documento');
        abort_unless($id === null || is_string($id), 403);
        $documento = $recebimento->documento($id, $escola, $aluno)?->id;

        return $this->formulario($municipality, $school, $student, $documento);
    }

    public function store(Request $request, string $municipio, string $escola, string $aluno, RecebimentoDeOriginal $recebimento): Response
    {
        [$municipality, $school, $student] = $recebimento->escopo($request, $escola, $aluno, gravar: true);
        $id = $request->input('documento');
        abort_unless($id === null || is_string($id), 403);
        $documento = $recebimento->documento($id, $escola, $aluno)?->id;
        try {
            $resultado = $recebimento->receber($request, $escola, $aluno);
        } catch (FalhaDeRecebimento $e) {
            $status = in_array($e->codigo, ['registro', 'armazenamento', 'integridade'], true) ? 503 : 422;
            $mensagem = $e->getMessage();
            if ($request->expectsJson()) {
                return response()->json(['motivo' => $e->codigo, 'message' => $mensagem], $status)
                    ->header('Cache-Control', 'private, no-store');
            }

            return $this->formulario($municipality, $school, $student, $documento, mensagem: $mensagem, status: $status);
        }
        $status = $resultado['duplicado'] ? 200 : 201;
        if ($request->expectsJson()) {
            return response()->json($resultado, $status)->header('Cache-Control', 'private, no-store');
        }

        return $this->formulario($municipality, $school, $student, null, resultado: $resultado, status: $status);
    }

    private function formulario($municipality, $school, $student, ?string $documento, ?array $resultado = null, ?string $mensagem = null, int $status = 200): Response
    {
        $limite = UploadLimit::label(LimitesDoAcervo::bytes());

        return response()->view('archive.receive', compact('municipality', 'school', 'student', 'documento', 'resultado', 'mensagem', 'limite'), $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
