<?php

namespace App\PrimeiraInfancia;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class History
{
    public const SECTORS = [
        'education' => 'Educação',
        'social' => 'Assistência Social',
    ];

    public const EVENTS = [
        'entry' => 'Entrada da ficha', 'crossing' => 'Cruzamento',
        'decision' => 'Decisão de situação', 'contact' => 'Contato',
        'action' => 'Providência', 'queue' => 'Pedido de vaga',
        'feedback' => 'Devolutiva', 'print' => 'Emissão de impresso',
    ];

    // Chamado na mesma transação e sob o lock da ficha que originou o evento.
    // Nenhum texto livre da criança ou família vai para o histórico.
    public static function record(string $referral, string $event, User|string $actor, string $sector, string $detail, ?int $sourceVersion = null): void
    {
        if (! isset(self::EVENTS[$event], self::SECTORS[$sector])) {
            throw new InvalidArgumentException('Evento ou setor inválido.');
        }
        $user = User::query()->findOrFail($actor instanceof User ? $actor->id : $actor);
        $db = DB::connection('tenant');
        $query = $db->table('pi_events')->where('referral_id', $referral);
        $previous = (clone $query)->where('event_type', $event)->orderByDesc('sequence')->value('id');
        $db->table('pi_events')->insert([
            'id' => (string) Str::uuid(), 'referral_id' => $referral,
            'sequence' => 1 + (int) $query->max('sequence'),
            'event_type' => $event, 'previous_event_id' => $previous,
            'actor_id' => $user->id, 'actor_name' => $user->name, 'sector' => $sector,
            'detail' => $detail, 'source_version' => $sourceVersion,
        ]);
    }

    public static function entries(string $referral): array
    {
        return DB::connection('tenant')->table('pi_events')->where('referral_id', $referral)->orderBy('sequence')->get()->all();
    }

    public static function entry(string $referral): ?object
    {
        return DB::connection('tenant')->table('pi_events')->where('referral_id', $referral)->where('event_type', 'entry')->first();
    }

    public static function sector(string $sector): string
    {
        return self::SECTORS[$sector] ?? 'Setor não registrado';
    }

    public static function dateTime(?string $date): string
    {
        return $date === null ? 'Não registrada' : Carbon::parse($date)->timezone('America/Sao_Paulo')->format('d/m/Y H:i:s');
    }
}
