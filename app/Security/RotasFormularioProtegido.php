<?php

namespace App\Security;

use Illuminate\Http\Request;

/**
 * Telas cujos formulários nunca podem ficar na sessão nem em cache:
 * documentos profissionais e catálogo técnico do PNAE (N02f, N02g).
 * Cada rota aponta para a tela de retorno após o desafio de 2FA.
 * Centralizado aqui para TwoFactorSession e SecurityHeaders não
 * acumularem listas próprias a cada tela nova.
 */
final class RotasFormularioProtegido
{
    private const ROTAS = [
        'meals.nutritionists.index' => 'meals.nutritionists.index',
        'meals.nutritionists.store' => 'meals.nutritionists.index',
        'meals.nutritionists.close-form' => 'meals.nutritionists.index',
        'meals.nutritionists.close' => 'meals.nutritionists.index',
        'meals.nutritionist.index' => 'meals.nutritionist.index',
        'meals.catalog.index' => 'meals.nutritionist.index',
        'meals.catalog.show' => 'meals.nutritionist.index',
        'meals.catalog.create' => 'meals.nutritionist.index',
        'meals.catalog.item' => 'meals.nutritionist.index',
        'meals.catalog.publish' => 'meals.nutritionist.index',
        'meals.confirmation.index' => 'meals.nutritionist.index',
        'meals.confirmation.show' => 'meals.nutritionist.index',
        'meals.confirmation.store' => 'meals.nutritionist.index',
    ];

    public static function protegida(Request $request): bool
    {
        return self::retorno($request) !== null;
    }

    /** Nome da rota de retorno após o desafio, ou null se a rota não é protegida. */
    public static function retorno(Request $request): ?string
    {
        $name = $request->route()?->getName();

        return is_string($name) ? (self::ROTAS[$name] ?? null) : null;
    }
}
