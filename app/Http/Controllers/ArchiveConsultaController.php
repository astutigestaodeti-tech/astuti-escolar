<?php

namespace App\Http\Controllers;

use App\Archive\ConsultaDeAcervo;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class ArchiveConsultaController extends Controller
{
    private const PRIVADO = ['Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff'];

    public function index(Request $request, string $municipio, string $escola, string $aluno, ConsultaDeAcervo $consulta): Response
    {
        try {
            $dados = $consulta->listar($request, $escola, $aluno);

            return response()->view('archive.index', $dados, 200, self::PRIVADO);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() === 404) {
                return $this->falha('Não encontrado.', 404);
            }

            throw $e;
        } catch (Throwable) {
            return $this->falha('Não foi possível consultar o acervo. Tente novamente.', 503);
        }
    }

    public function original(Request $request, string $municipio, string $escola, string $aluno, string $versao, ConsultaDeAcervo $consulta): Response
    {
        try {
            $dados = $consulta->original($request, $escola, $aluno, $versao);
            if ($dados['resultado'] !== 'integro') {
                return $this->falha('Original indisponível. Procure a gestão responsável pelo acervo.', 409);
            }
            $extensao = match ($dados['tipo']) {
                'application/pdf' => 'pdf',
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
            };
            $nome = 'historico-anterior-v'.$dados['numero'].'.'.$extensao;

            // Sem BinaryFileResponse, X-Sendfile, URL temporária ou reabertura.
            // O corpo são os bytes da única leitura verificada.
            return response($dados['bytes'], 200, [
                ...self::PRIVADO,
                'Content-Type' => $dados['tipo'],
                'Content-Disposition' => 'inline; filename="'.$nome.'"',
                'Content-Length' => (string) strlen($dados['bytes']),
                'Accept-Ranges' => 'none',
            ]);
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() === 404) {
                return $this->falha('Não encontrado.', 404);
            }

            throw $e;
        } catch (Throwable) {
            // QueryException pode incluir os dados internos: não expor nem reportar.
            return $this->falha('Não foi possível abrir o original. Procure a gestão responsável pelo acervo.', 503);
        }
    }

    private function falha(string $mensagem, int $status): Response
    {
        return response($mensagem, $status, [...self::PRIVADO, 'Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
