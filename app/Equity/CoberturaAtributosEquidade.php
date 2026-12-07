<?php

namespace App\Equity;

use App\Models\Tenant\SchoolYear;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Cobertura cadastral na emissão dos vínculos vigentes na referência.
 * Escolas previamente autorizadas pelo chamador. Não é uma fotografia
 * histórica dos atributos nem uma saída pronta para divulgação.
 */
final class CoberturaAtributosEquidade
{
    public function __construct(private readonly UniversoTemporalEquidade $universo) {}

    /** @param  list<string>  $escolas */
    public function para(array $escolas, SchoolYear $ano, string $dataReferencia): array
    {
        $resultado = [
            'ano_letivo' => $ano->year,
            'referencia' => $dataReferencia,
            'atributos_na_emissao' => today()->toDateString(),
            'disponivel' => $this->universo->referenciaDisponivel($ano, $dataReferencia),
            'disponibilidade_temporal' => 'indisponivel',
            'rotulo_temporal' => 'Atributos cadastrais vigentes na emissão; não existe histórico temporal dos atributos. A data de referência seleciona vínculos, não comprova atributos nessa data.',
            'rotulo_educacao_especial' => 'Informado significa presença de registro estruturado, mesmo vazio. Sem informação significa sem registro, não declaração de inexistência de deficiência.',
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'rotulo' => 'Contagens internas: não divulgar em tela ou PDF sem projeção de divulgação.',
            'escolas' => [],
        ];
        if (! $resultado['disponivel'] || $escolas === []) {
            return $resultado;
        }

        $db = DB::connection('tenant');
        if ($db->transactionLevel() > 0) {
            return $this->agregar($escolas, $ano, $dataReferencia, $resultado);
        }

        return $db->transaction(function () use ($db, $escolas, $ano, $dataReferencia, $resultado): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->agregar($escolas, $ano, $dataReferencia, $resultado);
        });
    }

    private function agregar(array $escolas, SchoolYear $ano, string $data, array $resultado): array
    {
        $candidatos = $this->universo->vinculosNaReferencia($escolas, $ano, $data);
        // Pendentes nunca entram na cobertura dos atributos, nem precisam
        // ter seus atributos consultados. Uma leitura em lote dos vigentes.
        $ids = $candidatos->flatMap(fn (Collection $linhas): array => $linhas->whereNull('pendencia')->pluck('matricula')->all())
            ->values()->all();
        $atributos = $this->universo->recortesParaVinculos($escolas, $ano, $ids, somenteRegistroEducacaoEspecial: true);

        foreach ($candidatos as $escola => $vinculos) {
            $pendentes = $vinculos->whereNotNull('pendencia')->count();
            $vigentes = $vinculos->whereNull('pendencia');
            $cobertura = [];
            foreach (UniversoTemporalEquidade::RECORTES as $dimensao => $categorias) {
                $cobertura[$dimensao] = [
                    'informado' => 0,
                    'nao_declarado' => 0,
                    'sem_informacao' => 0,
                    'pendentes_universo' => $pendentes,
                ];
            }

            foreach ($vigentes as $vinculo) {
                $atributo = $atributos->get($vinculo['matricula']);
                if ($atributo === null || $atributo['escola'] !== $escola) {
                    throw new LogicException('Universo e cobertura de atributos de equidade divergentes.');
                }
                foreach ($cobertura as $dimensao => $contagens) {
                    $situacao = $this->situacao($dimensao, $atributo['recortes'][$dimensao] ?? null);
                    $cobertura[$dimensao][$situacao]++;
                }
            }

            $resultado['escolas'][$escola] = [
                'candidatos' => $vinculos->count(),
                'vigentes' => $vigentes->count(),
                'pendentes_universo' => $pendentes,
                'cobertura' => $cobertura,
            ];
        }
        ksort($resultado['escolas']);

        return $resultado;
    }

    private function situacao(string $dimensao, ?string $grupo): string
    {
        return match (true) {
            ! in_array($grupo, UniversoTemporalEquidade::RECORTES[$dimensao], true) => 'sem_informacao',
            $grupo === 'nao_declarada' => 'nao_declarado',
            $grupo === 'sem_informacao', $dimensao === 'deficiencia' && $grupo === 'nao' => 'sem_informacao',
            default => 'informado',
        };
    }
}
