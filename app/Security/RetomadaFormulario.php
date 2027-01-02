<?php

namespace App\Security;

use App\EducacaoEspecial\TextoPedagogico;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class RetomadaFormulario
{
    public const FLASH = 'astuti.retomada_formulario';

    // Somente estes formulários têm autorização expressa para reenviar
    // o conteúdo acadêmico. Os demais da lista LGPD permanecem sem input.
    private const CAMPOS = [
        'academic.assessment-policy.store' => ['stage_group', 'version', 'form', 'maximum', 'decimals', 'minimum', 'attendance_minimum', 'formula', 'weights', 'rounding', 'concepts_text', 'instruments', 'parallel_recovery', 'final_recovery', 'partial_recovery', 'recovery_rule', 'justified_absences', 'recalculate', 'reason'],
        'school.classes.grades.store' => ['school_year_id', 'periodo', 'componente', 'grades', 'reason'],
        'school.classes.grades.correct' => ['school_year_id', 'periodo', 'componente', 'grades', 'reason'],
        'school.classes.opinions.store' => ['matricula', 'periodo', 'action', 'policy_version', 'revision', 'opinion', 'reason', 'sem_parecer'],
    ];

    /** Formulários com reenvio expresso; os demais seguem o desafio homologado. */
    public static function autorizada(Request $request): bool
    {
        return isset(self::CAMPOS[$request->route()?->getName()]);
    }

    public function recusar(Request $request): ?RedirectResponse
    {
        $name = $request->route()?->getName();
        // Formulários da lista LGPD sem autorização expressa mantêm o fluxo
        // já homologado: desafio do código e volta à tela, sem conteúdo.
        if (RotasFormularioProtegido::protegida($request) && ! isset(self::CAMPOS[$name])) {
            return null;
        }
        $url = RotasFormularioProtegido::urlRetomada($request) ?? $this->referer($request);
        if ($url === null) {
            return null;
        }

        $session = $request->session();
        $session->forget(['_old_input', 'astuti.two_factor.pending_input', 'url.intended', self::FLASH]);
        $allowed = self::CAMPOS[$name] ?? null;
        $protected = RotasFormularioProtegido::protegida($request) && $allowed === null;
        $raw = $request->request->all();
        $safe = $protected ? [] : $this->sanitize($allowed === null ? $raw : array_intersect_key($raw, array_flip($allowed)));

        // Não levar dados clínicos nem texto recusado à sessão de retomada.
        if ($name === 'school.classes.opinions.store') {
            foreach (['opinion' => 4000, 'reason' => 500] as $key => $max) {
                if (isset($safe[$key]) && (! is_string($safe[$key]) || TextoPedagogico::motivo(trim(str_replace(["\r\n", "\r", "\n"], ' ', $safe[$key])), $max) !== null)) {
                    unset($safe[$key]);
                }
            }
        }

        if (strlen(serialize($safe)) > 32768) {
            $safe = [];
        }

        // Só reenviar automaticamente se não faltou nenhum campo funcional.
        // Arquivos, segredos e dados protegidos nunca são reconstituídos.
        $functional = array_diff_key($raw, array_flip(['_token']));
        $retry = ! $protected && $safe !== [] && $safe === $functional && $request->allFiles() === [];
        if ($allowed !== null && ! $protected) {
            $query = [];
            foreach (['periodo', 'componente'] as $key) {
                if (is_string($safe[$key] ?? null) && Str::isUuid($safe[$key])) {
                    $query[$key] = $safe[$key];
                }
            }
            if ($name === 'academic.assessment-policy.store' && in_array($safe['stage_group'] ?? null, ['infant', 'early', 'late', 'eja'], true)) {
                $query['grupo'] = $safe['stage_group'];
            }
            // A rota explícita é fixa; preservar somente seletores validados.
            $url = strtok($url, '?').($query === [] ? '' : '?'.http_build_query($query));
        }

        $session->flash(self::FLASH, [
            'user_id' => $request->user()->id,
            'target' => $url,
            'action' => $retry ? $request->getPathInfo() : null,
            'retry' => $retry,
        ]);

        $response = redirect()->to($url, 303);

        return $safe === [] ? $response : $response->withInput($safe);
    }

    /** Referer da mesma origem e GET da mesma URI/rota parametrizada. */
    private function referer(Request $request): ?string
    {
        $raw = $request->headers->get('referer');
        if (! is_string($raw) || strlen($raw) > 4096) {
            return null;
        }
        $parts = parse_url($raw);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || ! isset($parts['scheme'], $parts['host'], $parts['path'])) {
            return null;
        }
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if ($origin !== $request->getSchemeAndHttpHost() || $parts['path'] !== $request->getPathInfo()) {
            return null;
        }
        try {
            $get = app(Router::class)->getRoutes()->match(Request::create($raw, 'GET'));
        } catch (HttpExceptionInterface) {
            return null;
        }

        if ($get->getName() === null || $get->parameters() !== $request->route()->parameters()) {
            return null;
        }

        // Não copiar query arbitrária para a sessão.
        return URL::route($get->getName(), $get->parameters(), false);
    }

    public function sanitize(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            if (! preg_match('/\A[a-zA-Z0-9_-]+\z/D', (string) $key) || preg_match('/password|senha|secret|segredo|token|csrf|api_key|chave|credential|codigo|código|(^|_)code($|_)|arquivo|file|upload|anexo|document|laudo|cid|diagnos|saude|saúde|medical|recovery_code|cpf|rg_number/i', (string) $key)
                || in_array($key, ['_method', 'two_factor'], true)) {
                continue;
            }
            if (is_array($value)) {
                $result[$key] = $this->sanitize($value);
            } elseif (is_scalar($value) || $value === null) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** Nomes HTML de campos em arrays, sem serialização de dados em script. */
    public static function fields(array $data, string $prefix = ''): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';
            if (is_array($value)) {
                $fields = [...$fields, ...self::fields($value, $name)];
            } else {
                $fields[] = ['name' => $name, 'value' => $value];
            }
        }

        return $fields;
    }

    public static function current(Request $request): ?array
    {
        $data = $request->session()->get(self::FLASH);

        if (! is_array($data) || ($data['user_id'] ?? null) !== $request->user()?->id
            || ($data['target'] ?? null) !== $request->getRequestUri()) {
            return null;
        }
        $request->attributes->set(self::FLASH, true);

        return $data;
    }
}
