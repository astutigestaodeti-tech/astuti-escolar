<?php

namespace App\Educacenso;

use App\Models\Tenant\InepIdentifier;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\StaffCensus;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use ZipArchive;

/**
 * Leitura do arquivo de exportação que o Educacenso devolve (mesmo leiaute
 * da importação, com os códigos do Inep preenchidos). Não grava nada: monta
 * a lista de vínculos a confirmar. Pessoa só é vinculada quando nome e data
 * de nascimento do arquivo conferem com o cadastro.
 */
final class RetornoDoEducacenso
{
    public const NOVO = 'novo';

    public const IGUAL = 'igual';

    public const CONFLITO = 'conflito';

    public const DIVERGENTE = 'divergente';

    public const NAO_ENCONTRADO = 'nao_encontrado';

    public const SITUACOES = [
        self::NOVO => 'Será gravado',
        self::IGUAL => 'Já estava gravado',
        self::CONFLITO => 'Conflito com código já gravado',
        self::DIVERGENTE => 'Nome ou nascimento não conferem',
        self::NAO_ENCONTRADO => 'Não encontrado no Astuti',
    ];

    public const TAMANHO_MAXIMO = 20 * 1024 * 1024;

    private const MAXIMO_DE_ERROS = 20;

    /** @var list<string> problemas de formato; com qualquer um, nada é gravado */
    public array $erros = [];

    /** @var list<array{tipo: string, entidade: ?string, codigo: string, atual: ?string, situacao: string, escola: string, descricao: string, motivo: ?string}> */
    public array $itens = [];

    /** @var list<string> códigos Inep de escolas do arquivo que não são desta rede */
    public array $escolasDeFora = [];

    public int $escolas = 0;

    private array $blocosConfirmacao = [];

    private array $estado = [];

    private function __construct(public readonly int $ano, public readonly string $sha256) {}

    /** Lê um .txt ou um .zip com um .txt dentro. */
    public static function doArquivo(string $caminho, string $nomeOriginal, int $ano): self
    {
        $tamanho = @filesize($caminho);
        $sha256 = $tamanho !== false && $tamanho <= self::TAMANHO_MAXIMO ? @hash_file('sha256', $caminho) : false;
        $retorno = new self($ano, $sha256 === false ? hash('sha256', '') : $sha256);
        if ($tamanho === false || $tamanho > self::TAMANHO_MAXIMO || $sha256 === false) {
            $retorno->erros[] = 'O arquivo não pôde ser lido ou passa de 20 MB.';

            return $retorno;
        }

        if (! str_ends_with(strtolower($nomeOriginal), '.zip')) {
            $bytes = @file_get_contents($caminho, false, null, 0, self::TAMANHO_MAXIMO + 1);
            if ($bytes === false || strlen($bytes) !== $tamanho || hash('sha256', $bytes) !== $retorno->sha256) {
                $retorno->erros[] = 'Não consegui ler o arquivo integralmente.';

                return $retorno;
            }

            return self::doTexto($bytes, $ano, $retorno->sha256);
        }

        if (! class_exists(ZipArchive::class)) {
            $retorno->erros[] = 'Este servidor não abre .zip. Extraia o .txt e envie só ele.';

            return $retorno;
        }
        $zip = new ZipArchive;
        if (@$zip->open($caminho, ZipArchive::CHECKCONS) !== true) {
            $retorno->erros[] = 'Não consegui abrir o .zip. Confira se é o arquivo baixado do Educacenso.';

            return $retorno;
        }
        try {
            $stat = $zip->numFiles === 1 ? $zip->statIndex(0) : false;
            $nome = str_replace('\\', '/', (string) ($stat['name'] ?? ''));
            if ($stat === false || ! str_ends_with(strtolower($nome), '.txt')
                || str_starts_with($nome, '/') || str_contains($nome, ':')
                || in_array('..', explode('/', $nome), true)
                || ($stat['size'] ?? PHP_INT_MAX) > self::TAMANHO_MAXIMO) {
                $retorno->erros[] = 'O .zip deve ter um único .txt de até 20 MB, sem caminho inseguro.';

                return $retorno;
            }
            $stream = @$zip->getStreamIndex(0);
            if ($stream === false) {
                $retorno->erros[] = 'Não consegui ler o .txt dentro do .zip.';

                return $retorno;
            }
            try {
                $bytes = @stream_get_contents($stream, self::TAMANHO_MAXIMO + 1);
                $fim = feof($stream);
            } finally {
                @fclose($stream);
            }
            if ($bytes === false || ! $fim || strlen($bytes) > self::TAMANHO_MAXIMO
                || strlen($bytes) !== $stat['size'] || hash('crc32b', $bytes) !== sprintf('%08x', $stat['crc'])) {
                $retorno->erros[] = 'O tamanho ou a integridade do .txt no .zip não conferem.';

                return $retorno;
            }

            return self::doTexto($bytes, $ano, $retorno->sha256);
        } finally {
            $zip->close();
        }
    }

    public static function doTexto(string $bytes, int $ano, ?string $sha256 = null): self
    {
        $retorno = new self($ano, $sha256 ?? hash('sha256', $bytes));
        if (strlen($bytes) > self::TAMANHO_MAXIMO) {
            $retorno->erros[] = 'O arquivo passa de 20 MB.';
        } else {
            $retorno->ler($bytes);
        }

        return $retorno;
    }

    /** @return array<string, int> quantidade de itens por situação */
    public function contagem(): array
    {
        $saida = array_fill_keys(array_keys(self::SITUACOES), 0);
        foreach ($this->itens as $item) {
            $saida[$item['situacao']]++;
        }

        return $saida;
    }

    /** @return list<array{tipo: string, entidade: string, codigo: string}> só o que será gravado */
    public function plano(): array
    {
        $plano = [];
        foreach ($this->itens as $item) {
            if ($item['situacao'] === self::NOVO) {
                $plano[] = ['tipo' => $item['tipo'], 'entidade' => (string) $item['entidade'], 'codigo' => $item['codigo']];
            }
        }

        return $plano;
    }

    private function ler(string $bytes): void
    {
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
        }
        $leiaute = Leiaute::do($this->ano);
        $tamanhos = [];
        foreach ($leiaute->registros() as $registro) {
            $tamanhos[$registro] = count($leiaute->campos($registro));
        }

        /** @var array<string, array{turmas: array, pessoas: array, matriculas: array}> $blocos */
        $blocos = [];
        $escola = null;
        foreach (preg_split('/\r\n|\r|\n/', $bytes) as $numero => $linha) {
            if (trim($linha) === '') {
                continue;
            }
            $campos = explode('|', $linha);
            $tipo = $campos[0];
            if ($tipo === '99') {
                break;
            }
            if (! isset($tamanhos[$tipo])) {
                $this->erro('Linha '.($numero + 1).': tipo de registro desconhecido.');

                continue;
            }
            // Aceita o pipe final, cuja presença ainda aguarda confirmação do Inep.
            if (count($campos) === $tamanhos[$tipo] + 1 && end($campos) === '') {
                array_pop($campos);
            }
            if (count($campos) !== $tamanhos[$tipo]) {
                $this->erro('Linha '.($numero + 1).": o registro {$tipo} tem ".count($campos)." campos; o leiaute {$this->ano} pede {$tamanhos[$tipo]}.");

                continue;
            }
            $c = fn (int $campo): string => trim($campos[$campo - 1]);
            if ($tipo === '00') {
                $escola = $c(2);
                $blocos[$escola] ??= ['turmas' => [], 'pessoas' => [], 'matriculas' => []];

                continue;
            }
            if ($escola === null || $c(2) !== $escola) {
                $this->erro('Linha '.($numero + 1).': registro fora do bloco da sua escola.');

                continue;
            }
            if ($tipo === '20' || $tipo === '30') {
                $grupo = $tipo === '20' ? 'turmas' : 'pessoas';
                $valor = $tipo === '20' ? $c(4) : ['id' => $c(4), 'nome' => $c(6), 'nascimento' => $c(7)];
                if (isset($blocos[$escola][$grupo][$c(3)]) && $blocos[$escola][$grupo][$c(3)] !== $valor) {
                    $this->erro('Linha '.($numero + 1).': cadastro repetido com dados divergentes.');

                    continue;
                }
                $blocos[$escola][$grupo][$c(3)] = $valor;
            } elseif ($tipo === '60') {
                $blocos[$escola]['matriculas'][] = ['pessoa' => $c(3), 'turma' => $c(5), 'matricula' => $c(7)];
            }
        }
        if ($blocos === [] && $this->erros === []) {
            $this->erro('O arquivo não tem nenhum registro 00 de escola.');
        }
        if ($this->erros !== []) {
            return;
        }

        $this->blocosConfirmacao = $blocos;
        foreach ($this->blocosConfirmacao as &$bloco) {
            foreach ($bloco['pessoas'] as &$pessoa) {
                $pessoa = [
                    'id' => $pessoa['id'],
                    'nome_hash' => self::assinatura(self::nomeLimpo($pessoa['nome'])),
                    'nascimento_hash' => self::assinatura($pessoa['nascimento']),
                ];
            }
            unset($pessoa);
        }
        unset($bloco);
        $this->resolverBlocos($blocos);
    }

    /** Critérios mínimos e assinatura do estado conferido, sem nomes ou datas de nascimento. */
    public function confirmacao(): array
    {
        return ['blocos' => $this->blocosConfirmacao, 'estado' => self::assinatura($this->estado)];
    }

    public static function revalidar(int $ano, string $sha256, array $confirmacao): self
    {
        $retorno = new self($ano, $sha256);
        $retorno->blocosConfirmacao = $confirmacao['blocos'];
        $retorno->resolverBlocos($confirmacao['blocos']);

        return $retorno;
    }

    private static function assinatura(mixed $valor): string
    {
        return hash_hmac('sha256', json_encode($valor, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function registrarEstado(string $chave, Collection $registros, array $campos): void
    {
        $this->estado[$chave] = self::assinatura($registros->map(fn ($registro): array => $registro->only($campos))
            ->sortBy(fn (array $registro): string => json_encode($registro, JSON_THROW_ON_ERROR))->values()->all());
    }

    private function resolverBlocos(array $blocos): void
    {
        $escolas = School::query()->whereIn('inep_code', array_map('strval', array_keys($blocos)))->get()->keyBy('inep_code');
        $this->registrarEstado('escolas', $escolas, ['id', 'inep_code', 'name', 'status', 'updated_at']);
        foreach ($blocos as $codigo => $bloco) {
            $codigo = (string) $codigo;
            $school = $escolas->get($codigo);
            if ($school === null) {
                $this->escolasDeFora[] = $codigo;

                continue;
            }
            $this->escolas++;
            $this->resolver($school, $bloco);
        }
        $this->conferirDuplicidades();
    }

    private function conferirDuplicidades(): void
    {
        $porCodigo = $porEntidade = [];
        foreach ($this->itens as $item) {
            if ($item['entidade'] !== null && in_array($item['situacao'], [self::NOVO, self::IGUAL, self::CONFLITO], true)) {
                $porCodigo[$item['tipo'].'|'.$item['codigo']][$item['entidade']] = true;
                $porEntidade[$item['tipo'].'|'.$item['entidade']][$item['codigo']] = true;
            }
        }
        $vistos = [];
        foreach ($this->itens as $indice => &$item) {
            if ($item['situacao'] !== self::NOVO) {
                continue;
            }
            $entidade = $item['tipo'].'|'.$item['entidade'];
            $codigo = $item['tipo'].'|'.$item['codigo'];
            $codigoRepetido = $item['tipo'] !== InepIdentifier::STAFF_MEMBER && count($porCodigo[$codigo]) > 1;
            if ($codigoRepetido || count($porEntidade[$entidade]) > 1) {
                $item['situacao'] = self::CONFLITO;
                $item['motivo'] = 'Identificação repetida ou divergente no próprio arquivo.';
            } elseif (isset($vistos[$entidade])) {
                unset($this->itens[$indice]);
            }
            $vistos[$entidade] = true;
        }
        unset($item);
        $this->itens = array_values($this->itens);
    }

    /** @param  array{turmas: array<string, string>, pessoas: array<string, array>, matriculas: list<array>}  $bloco */
    private function resolver(School $escola, array $bloco): void
    {
        $chave = DB::raw("upper(left(replace(id::text, '-', ''), 20))");
        $turmas = SchoolClassCensus::query()->with('schoolClass:id,name,school_id,school_year_id,status,updated_at')
            ->whereIn('census_code', array_map('strval', array_keys($bloco['turmas'])))
            ->get()->filter(fn (SchoolClassCensus $t): bool => $t->schoolClass?->school_id === $escola->id)->keyBy('census_code');
        $codigos = array_map('strval', array_keys($bloco['pessoas']));
        $alunos = Student::query()->whereIn($chave, $codigos)
            ->whereIn('id', StudentEnrollment::query()->where('school_id', $escola->id)->select('student_id'))
            ->get()->keyBy(fn (Student $s): string => CodigoCenso::dePessoa($s->id));
        $servidores = StaffMember::query()->where('school_id', $escola->id)->whereIn($chave, $codigos)
            ->get()->keyBy(fn (StaffMember $s): string => CodigoCenso::dePessoa($s->id));
        $nascimentoServidor = StaffCensus::query()->whereIn('staff_member_id', $servidores->pluck('id'))->pluck('birth_date', 'staff_member_id');
        $vinculos = StudentEnrollment::query()->whereIn('student_id', $alunos->pluck('id'))
            ->where('school_id', $escola->id)->orderByDesc('started_at')->orderBy('id')->get();
        $matriculas = $vinculos->whereIn('school_class_id', $turmas->pluck('school_class_id'));

        $prefixo = $escola->id.'|';
        $this->registrarEstado($prefixo.'turmas', $turmas, ['school_class_id', 'census_code', 'updated_at']);
        $this->registrarEstado($prefixo.'classes', $turmas->pluck('schoolClass')->filter(), ['id', 'name', 'school_id', 'school_year_id', 'status', 'updated_at']);
        $this->registrarEstado($prefixo.'alunos', $alunos, ['id', 'full_name', 'birth_date', 'updated_at']);
        $this->registrarEstado($prefixo.'servidores', $servidores, ['id', 'school_id', 'full_name', 'status', 'updated_at']);
        $this->estado[$prefixo.'nascimentos'] = self::assinatura($nascimentoServidor->sortKeys()->all());
        $this->registrarEstado($prefixo.'vinculos', $vinculos, ['id', 'student_id', 'school_id', 'school_year_id', 'school_class_id', 'status', 'started_at', 'ended_at', 'updated_at']);

        $entidades = [...$turmas->pluck('school_class_id'), ...$alunos->pluck('id'), ...$servidores->pluck('id'), ...$matriculas->pluck('id')];
        $gravados = InepIdentifier::query()->whereIn('entity_id', $entidades)->get()->keyBy(fn ($i): string => $i->kind.'|'.$i->entity_id);
        $codigosNoArquivo = [...array_values($bloco['turmas']), ...array_column($bloco['pessoas'], 'id'), ...array_column($bloco['matriculas'], 'matricula')];
        $usados = InepIdentifier::query()->whereIn('inep_code', array_values(array_filter($codigosNoArquivo, fn ($c) => $c !== '')))
            ->get()->groupBy(fn ($i): string => $i->kind.'|'.$i->inep_code);
        $this->registrarEstado($prefixo.'gravados', $gravados, ['id', 'kind', 'entity_id', 'inep_code', 'census_year', 'updated_at']);
        $this->registrarEstado($prefixo.'usados', $usados->flatten(1), ['id', 'kind', 'entity_id', 'inep_code', 'census_year', 'updated_at']);

        $registrar = function (string $tipo, ?string $entidade, string $codigo, string $descricao, ?string $motivo = null) use ($escola, $gravados, $usados): void {
            $atual = $entidade === null ? null : $gravados->get($tipo.'|'.$entidade)?->inep_code;
            // O mesmo profissional tem um único ID Inep e um cadastro por
            // escola: a migration 000058 permite o código repetido entre
            // cadastros de servidor (índice parcial), então não é conflito.
            $outro = $tipo !== InepIdentifier::STAFF_MEMBER && $entidade !== null
                && $usados->get($tipo.'|'.$codigo, collect())->contains(fn ($i): bool => $i->entity_id !== $entidade);
            $situacao = match (true) {
                $entidade === null => self::NAO_ENCONTRADO,
                $motivo !== null => self::DIVERGENTE,
                $atual === $codigo => self::IGUAL,
                $atual !== null || $outro => self::CONFLITO,
                default => self::NOVO,
            };
            if ($situacao === self::CONFLITO) {
                $motivo = $atual !== null ? 'Já tem o código '.$atual.' gravado.' : 'O código já está gravado para outro cadastro.';
            }
            $this->itens[] = [
                'tipo' => $tipo, 'entidade' => $entidade, 'codigo' => $codigo, 'atual' => $atual,
                'situacao' => $situacao, 'escola' => $escola->name, 'descricao' => $descricao, 'motivo' => $motivo,
            ];
        };

        $conferidas = [];
        foreach ($bloco['turmas'] as $codigoProprio => $codigoInep) {
            if (preg_match('/^\d{1,20}$/', $codigoInep) !== 1) {
                continue;
            }
            $turma = $turmas->get((string) $codigoProprio);
            $registrar(InepIdentifier::SCHOOL_CLASS, $turma?->school_class_id, $codigoInep, 'Turma '.($turma?->schoolClass?->name ?? $codigoProprio));
        }
        foreach ($bloco['pessoas'] as $codigoProprio => $pessoa) {
            if (preg_match('/^\d{12}$/', $pessoa['id']) !== 1) {
                continue;
            }
            $codigoProprio = (string) $codigoProprio;
            if ($aluno = $alunos->get($codigoProprio)) {
                $registrar(InepIdentifier::STUDENT, $aluno->id, $pessoa['id'], 'Aluno '.$aluno->full_name,
                    self::conferir($aluno->full_name, $aluno->birth_date?->format('d/m/Y'), $pessoa));
                $conferidas[$aluno->id] = $this->itens[array_key_last($this->itens)]['situacao'];
            } elseif ($servidor = $servidores->get($codigoProprio)) {
                $nascimento = $nascimentoServidor->get($servidor->id);
                $registrar(InepIdentifier::STAFF_MEMBER, $servidor->id, $pessoa['id'], 'Servidor '.$servidor->full_name,
                    self::conferir($servidor->full_name, $nascimento === null ? null : date('d/m/Y', strtotime((string) $nascimento)), $pessoa));
            } else {
                $registrar(InepIdentifier::STUDENT, null, $pessoa['id'], 'Pessoa '.($pessoa['nome'] ?? 'não identificada'));
            }
        }
        foreach ($bloco['matriculas'] as $vinculo) {
            if (preg_match('/^\d{1,20}$/', $vinculo['matricula']) !== 1) {
                continue;
            }
            $aluno = $alunos->get($vinculo['pessoa']);
            $turma = $turmas->get($vinculo['turma']);
            $matricula = $aluno === null || $turma === null ? null
                : $matriculas->first(fn (StudentEnrollment $m): bool => $m->student_id === $aluno->id && $m->school_class_id === $turma->school_class_id);
            // A matrícula só é vinculada quando a pessoa do arquivo conferiu com o cadastro.
            $pessoaConferida = $aluno !== null && in_array($conferidas[$aluno->id] ?? null, [self::NOVO, self::IGUAL, self::CONFLITO], true);
            $registrar(InepIdentifier::ENROLLMENT, $matricula?->id, $vinculo['matricula'],
                'Matrícula de '.($aluno?->full_name ?? $bloco['pessoas'][$vinculo['pessoa']]['nome'] ?? 'pessoa não identificada').' em '.($turma?->schoolClass?->name ?? 'turma não identificada'),
                $matricula !== null && ! $pessoaConferida ? 'O aluno desta matrícula não conferiu com o cadastro.' : null);
        }
    }

    /**
     * Nome e nascimento do arquivo contra o cadastro. Devolve o motivo da
     * divergência ou null quando conferem.
     *
     * @param  array{nome: string, nascimento: string}  $pessoa
     */
    private static function conferir(string $nome, ?string $nascimento, array $pessoa): ?string
    {
        $nomeHash = $pessoa['nome_hash'] ?? self::assinatura(self::nomeLimpo($pessoa['nome']));
        $nascimentoHash = $pessoa['nascimento_hash'] ?? self::assinatura($pessoa['nascimento']);
        if (! hash_equals($nomeHash, self::assinatura(self::nomeLimpo($nome)))) {
            return 'O nome no arquivo é diferente do cadastro.';
        }
        if ($nascimento === null) {
            return 'Sem data de nascimento no cadastro para conferir.';
        }

        return hash_equals($nascimentoHash, self::assinatura($nascimento)) ? null : 'A data de nascimento no arquivo é diferente do cadastro.';
    }

    private static function nomeLimpo(?string $texto): string
    {
        return trim((string) preg_replace('/[^A-Z ]+/', '', (string) Texto::normalizar($texto)));
    }

    private function erro(string $mensagem): void
    {
        if (count($this->erros) < self::MAXIMO_DE_ERROS) {
            $this->erros[] = $mensagem;
        }
    }

    /** @return Collection<int, array> itens que pedem atenção, para a tela */
    public function problemas(): Collection
    {
        return collect($this->itens)->filter(fn (array $i): bool => in_array($i['situacao'], [self::CONFLITO, self::DIVERGENTE, self::NAO_ENCONTRADO], true))->values();
    }
}
