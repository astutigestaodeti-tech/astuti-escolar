<?php

namespace App\Equity;

use App\Attendance\CoberturaMensalPresenca;
use App\Models\Tenant\SchoolYear;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Evidência interna por vínculo-escola no mês, nunca indicador oficial.
 * O chamador fornece somente escolas autorizadas do tenant. Nenhuma saída
 * pode ser publicada antes de uma projeção de divulgação (PR6).
 */
final class FrequenciaMensalEquidade
{
    private const SOMAS = ['dias_com_chamada', 'presencas', 'faltas', 'justificadas'];

    private const COM_CHAMADA = 1;

    private const COM_PRESENCA = 2;

    private const COM_AUSENCIA = 4;

    public function __construct(
        private readonly UniversoTemporalEquidade $universo,
        private readonly CoberturaMensalPresenca $cobertura,
    ) {}

    /** @param list<string> $escolas */
    public function para(array $escolas, SchoolYear $ano, int $mes): array
    {
        if ($mes < 1 || $mes > 12) {
            throw new InvalidArgumentException('Mês inválido.');
        }

        $primeiro = CarbonImmutable::create($ano->year, $mes, 1);
        $inicio = $ano->start_date === null ? null : max($primeiro->toDateString(), $ano->start_date->toDateString());
        $fim = $ano->end_date === null ? null : min($primeiro->endOfMonth()->toDateString(), $ano->end_date->toDateString(), today()->toDateString());
        $resultado = [
            'ano_letivo' => $ano->year,
            'mes' => $mes,
            'inicio' => $inicio,
            'fim' => $fim,
            'atributos_na_emissao' => today()->toDateString(),
            'disponivel' => $inicio !== null && $fim !== null && $inicio <= $fim,
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'rotulo' => 'Contagens internas: não divulgar em tela ou PDF sem projeção de divulgação.',
            'pessoas_distintas_rede' => null,
            'escolas' => [],
        ];
        if (! $resultado['disponivel'] || $escolas === []) {
            return $resultado;
        }

        $db = DB::connection('tenant');
        if ($db->transactionLevel() > 0) {
            return $this->agregar($escolas, $ano, $mes, $resultado);
        }

        return $db->transaction(function () use ($db, $escolas, $ano, $mes, $resultado): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $this->agregar($escolas, $ano, $mes, $resultado);
        });
    }

    private function agregar(array $escolas, SchoolYear $ano, int $mes, array $resultado): array
    {
        // A cobertura já chama a projeção temporal uma vez e preserva suas
        // somas. O universo mensal é a união dos vínculos do período, não
        // uma fotografia no último dia, que perderia a origem da transferência.
        $coberturas = $this->cobertura->para($escolas, $ano, $mes);
        $ids = $coberturas->flatMap(fn (array $escola): array => array_column($escola['vinculos'], 'matricula'))->unique()->values()->all();
        $atributos = $this->universo->recortesParaVinculos($escolas, $ano, $ids);

        $pessoasRede = [];
        foreach ($coberturas as $escola => $dados) {
            $grupos = $this->gruposVazios();
            $total = $this->contagensVazias();
            foreach ($dados['vinculos'] as $linha) {
                $recorte = $atributos->get($linha['matricula']);
                if ($recorte === null || $recorte['escola'] !== $escola) {
                    // Não omitir um vínculo nem produzir percentual sobre
                    // uma população diferente da evidência temporal.
                    throw new LogicException('Universo mensal e recortes de equidade divergentes.');
                }

                $pessoasRede[$linha['aluno']] = true;
                $this->somar($total, $linha);
                foreach ($recorte['recortes'] as $dimensao => $grupo) {
                    $this->somar($grupos[$dimensao][$grupo], $linha);
                }
                if (in_array($recorte['recortes']['raca'], ['preta', 'parda', 'indigena'], true)) {
                    $this->somar($grupos['raca_agregada_ppi']['ppi'], $linha);
                }
            }

            foreach ($grupos as &$dimensao) {
                foreach ($dimensao as &$grupo) {
                    $this->finalizar($grupo);
                }
                unset($grupo);
            }
            unset($dimensao);
            $this->finalizar($total);
            $resultado['escolas'][$escola] = [
                'calendario_conhecido' => $dados['calendario_conhecido'],
                'total' => $total,
                'recortes' => $grupos,
            ];
        }
        $resultado['pessoas_distintas_rede'] = count($pessoasRede);
        ksort($resultado['escolas']);

        return $resultado;
    }

    private function gruposVazios(): array
    {
        $grupos = [];
        foreach (UniversoTemporalEquidade::RECORTES as $dimensao => $categorias) {
            foreach ($categorias as $categoria) {
                $grupos[$dimensao][$categoria] = $this->contagensVazias();
            }
        }
        $grupos['raca_agregada_ppi']['ppi'] = $this->contagensVazias();

        return $grupos;
    }

    private function contagensVazias(): array
    {
        return [
            // Mapa transitório: jamais integra a saída interna ou pública.
            '_pessoas' => [],
            'vinculos' => 0,
            ...array_fill_keys(self::SOMAS, 0),
            'vinculos_com_frequencia_calculada' => 0,
            'vinculos_com_pendencia' => 0,
            'vinculos_cobertura_completa' => 0,
            'vinculos_cobertura_parcial' => 0,
            'vinculos_cobertura_desconhecida' => 0,
            'vinculos_sem_chamada' => 0,
            'vinculos_sem_dias_letivos' => 0,
            'vinculos_pendentes_ou_cobertura_incompleta' => 0,
            'percentual' => null,
        ];
    }

    private function somar(array &$grupo, array $linha): void
    {
        $projecao = $linha['projecao'];
        // O mesmo aluno pode ter mais de um vínculo no período, inclusive
        // na mesma escola. Acumular a união de pessoas e de contribuintes.
        $aluno = $linha['aluno'];
        $grupo['_pessoas'][$aluno] = ($grupo['_pessoas'][$aluno] ?? 0)
            | ($projecao['dias_com_chamada'] > 0 ? self::COM_CHAMADA : 0)
            | ($projecao['presencas'] > 0 ? self::COM_PRESENCA : 0)
            | ($projecao['faltas'] + $projecao['justificadas'] > 0 ? self::COM_AUSENCIA : 0);
        $grupo['vinculos']++;
        foreach (self::SOMAS as $campo) {
            $grupo[$campo] += $projecao[$campo];
        }
        $grupo['vinculos_com_frequencia_calculada'] += (int) ($projecao['percentual'] !== null);
        $pendente = $projecao['pendencias'] !== [] || $linha['fonte_divergente'];
        $grupo['vinculos_com_pendencia'] += (int) $pendente;
        $campo = match ($linha['situacao']) {
            'completa' => 'vinculos_cobertura_completa',
            'parcial' => 'vinculos_cobertura_parcial',
            'desconhecida' => 'vinculos_cobertura_desconhecida',
            'sem_chamada' => 'vinculos_sem_chamada',
            'sem_dias_letivos' => 'vinculos_sem_dias_letivos',
        };
        $grupo[$campo]++;
        // Contar a união, sem duplicar um vínculo com vários problemas.
        $grupo['vinculos_pendentes_ou_cobertura_incompleta'] += (int) (
            $pendente || in_array($linha['situacao'], ['parcial', 'desconhecida', 'sem_chamada'], true)
            || ($linha['situacao'] === 'sem_dias_letivos' && $projecao['dias_com_chamada'] > 0)
        );
    }

    private function finalizar(array &$grupo): void
    {
        $grupo['pessoas_distintas'] = count($grupo['_pessoas']);
        $grupo['pessoas_com_chamada'] = 0;
        $grupo['pessoas_com_presenca'] = 0;
        $grupo['pessoas_com_ausencia'] = 0;
        foreach ($grupo['_pessoas'] as $sinais) {
            $grupo['pessoas_com_chamada'] += (int) (($sinais & self::COM_CHAMADA) !== 0);
            $grupo['pessoas_com_presenca'] += (int) (($sinais & self::COM_PRESENCA) !== 0);
            $grupo['pessoas_com_ausencia'] += (int) (($sinais & self::COM_AUSENCIA) !== 0);
        }
        unset($grupo['_pessoas']);

        // Mesma aritmética de dias efetivos da projeção, aplicada às somas,
        // não média de percentuais individuais arredondados. Sem percentual
        // quando a evidência do grupo é incompleta ou não existe denominador.
        if ($grupo['vinculos_pendentes_ou_cobertura_incompleta'] === 0 && $grupo['dias_com_chamada'] > 0) {
            $grupo['percentual'] = intdiv(100 * $grupo['presencas'], $grupo['dias_com_chamada']);
        }
    }
}
