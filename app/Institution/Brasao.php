<?php

namespace App\Institution;

use App\Models\Platform\Municipality;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Brasão da Prefeitura: um arquivo WebP por município.
 *
 * O brasão enviado na tela Dados da Prefeitura fica em storage/app/private/brasoes/{slug}.webp
 * (fora da pasta pública e fora do Git). Sem envio, vale o arquivo de instalação em
 * public/images/brasao-{slug}.webp. Toda tela e todo documento pegam o brasão por aqui.
 */
final class Brasao
{
    /** Limite do documento emitido: o brasão vai embutido (base64) no registro do documento. */
    public const MAX_BYTES = 262144;

    public const MAX_LADO = 512;

    public static function enviado(Municipality $municipality): ?string
    {
        $slug = self::slug($municipality);

        return $slug === null ? null : storage_path('app/private/brasoes/'.$slug.'.webp');
    }

    /** Caminho do brasão em uso: o enviado pela gestão, senão o da instalação. */
    public static function arquivo(Municipality $municipality): ?string
    {
        return self::arquivoPorSlug((string) $municipality->slug);
    }

    public static function arquivoPorSlug(string $slug): ?string
    {
        if (preg_match('/\A[a-z0-9-]+\z/D', $slug) !== 1) {
            return null;
        }
        $enviado = storage_path('app/private/brasoes/'.$slug.'.webp');
        if (is_file($enviado)) {
            return $enviado;
        }
        $instalacao = public_path('images/brasao-'.$slug.'.webp');

        return is_file($instalacao) ? $instalacao : null;
    }

    public static function base64PorSlug(string $slug): ?string
    {
        $arquivo = self::arquivoPorSlug($slug);
        if ($arquivo === null || filesize($arquivo) > self::MAX_BYTES) {
            return null;
        }

        return base64_encode((string) file_get_contents($arquivo));
    }

    public static function temEnviado(Municipality $municipality): bool
    {
        $enviado = self::enviado($municipality);

        return $enviado !== null && is_file($enviado);
    }

    /** Endereço para a tela. O parâmetro v muda quando o arquivo muda, para o navegador não usar o antigo. */
    public static function url(Municipality $municipality): ?string
    {
        $arquivo = self::arquivo($municipality);
        if ($arquivo === null) {
            return null;
        }
        if ($arquivo === self::enviado($municipality)) {
            return route('institution.crest', ['municipio' => $municipality->slug, 'v' => filemtime($arquivo)]);
        }

        return asset('images/brasao-'.$municipality->slug.'.webp');
    }

    /** Brasão em base64 para embutir no documento emitido; null quando não há ou passa do limite. */
    public static function base64(Municipality $municipality): ?string
    {
        return self::base64PorSlug((string) $municipality->slug);
    }

    /**
     * Grava o brasão enviado como WebP. PNG e JPEG são convertidos e reduzidos quando o
     * servidor tem a extensão GD; WebP é aceito como veio, dentro dos limites.
     */
    public static function salvar(Municipality $municipality, UploadedFile $arquivo): void
    {
        $destino = self::enviado($municipality) ?? throw new RuntimeException('Município sem identificador válido.');
        $conteudo = (string) file_get_contents($arquivo->getRealPath());
        $info = @getimagesizefromstring($conteudo);
        if ($info === false || ! in_array($info['mime'] ?? '', ['image/webp', 'image/png', 'image/jpeg'], true)) {
            throw new BrasaoInvalido('Envie o brasão em PNG, JPEG ou WebP.');
        }
        [$largura, $altura] = [$info[0], $info[1]];
        if ($largura < 48 || $altura < 48) {
            throw new BrasaoInvalido('O brasão precisa ter pelo menos 48 por 48 pixels.');
        }

        $precisaConverter = $info['mime'] !== 'image/webp' || max($largura, $altura) > self::MAX_LADO || strlen($conteudo) > self::MAX_BYTES;
        if ($precisaConverter) {
            if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
                throw new BrasaoInvalido('Este servidor não converte imagens. Envie o brasão em WebP, com até 512 pixels e 256 KB.');
            }
            $conteudo = self::converter($conteudo, $largura, $altura);
        }
        if (strlen($conteudo) > self::MAX_BYTES) {
            throw new BrasaoInvalido('O brasão ficou maior que 256 KB. Envie uma imagem mais simples ou menor.');
        }

        if (! is_dir(dirname($destino))) {
            mkdir(dirname($destino), 0750, true);
        }
        $temporario = $destino.'.'.bin2hex(random_bytes(4)).'.tmp';
        file_put_contents($temporario, $conteudo);
        rename($temporario, $destino);
    }

    /** Tira o brasão enviado; volta a valer o da instalação, se houver. */
    public static function remover(Municipality $municipality): bool
    {
        $enviado = self::enviado($municipality);

        return $enviado !== null && is_file($enviado) && unlink($enviado);
    }

    private static function converter(string $conteudo, int $largura, int $altura): string
    {
        $origem = imagecreatefromstring($conteudo);
        if ($origem === false) {
            throw new BrasaoInvalido('Não foi possível ler a imagem. Envie outro arquivo.');
        }
        $escala = min(1, self::MAX_LADO / max($largura, $altura));
        $novaLargura = max(1, (int) round($largura * $escala));
        $novaAltura = max(1, (int) round($altura * $escala));
        $destino = imagecreatetruecolor($novaLargura, $novaAltura);
        imagealphablending($destino, false);
        imagesavealpha($destino, true);
        imagefill($destino, 0, 0, imagecolorallocatealpha($destino, 0, 0, 0, 127));
        imagecopyresampled($destino, $origem, 0, 0, 0, 0, $novaLargura, $novaAltura, $largura, $altura);
        ob_start();
        imagewebp($destino, null, 85);

        return (string) ob_get_clean();
    }

    private static function slug(Municipality $municipality): ?string
    {
        $slug = (string) $municipality->slug;

        return preg_match('/\A[a-z0-9-]+\z/D', $slug) === 1 ? $slug : null;
    }
}
