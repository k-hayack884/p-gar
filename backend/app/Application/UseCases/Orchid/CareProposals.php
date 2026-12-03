<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Plant;
use App\Support\JapanTime;

final readonly class CareProposals
{
    public function __construct(
        private WateringProposal $watering,
        private FertilizingProposal $fertilizing,
        private RepottingProposal $repotting,
        private MovementProposal $movement,
    ) {}

    public function today(UserId $user): array
    {
        $now = now(JapanTime::TIMEZONE);
        $plants = Plant::orchidQuery()->where('user_id', $user->value)->get();
        if ($plants->isEmpty()) {
            return ['as_of' => $now->toIso8601String(), 'items' => []];
        }

        $inputs = new CareProposalInputs($user, $plants->modelKeys(), $now);
        $items = [];
        foreach ($plants as $plant) {
            $zone = $inputs->zone($plant->getAttribute('zone_id'));
            $watering = $this->watering->calculate($user, $plant, $now, $inputs);
            $fertilizing = $this->fertilizing->calculate($user, $plant, $now, $inputs);
            $repotting = $this->repotting->calculate($user, $plant, $now, $inputs);
            $movement = $this->movement->calculate($user, $plant, $now, $inputs);
            $fingerprint = hash('sha256', json_encode($movement, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $movement['calculated_at'] = $inputs->movementTime((int) $plant->getKey(), $fingerprint);
            $watering['next_check_on'] ??= null;
            $placementKnown = $zone?->getAttribute('exposure') !== null;
            $watering['urgency'] = $placementKnown && $watering['action'] === '今日水やり' ? 'medium' : null;
            $movement['urgency'] = $movement['action'] === '室内へ移動'
                && $movement['due_on'] === $now->toDateString()
                && ($movement['evidence']['forecast']['last_fetch_succeeded'] ?? null) === true ? 'medium' : null;
            $fertilizing['urgency'] = $placementKnown && $fertilizing['status'] === '次の水やり時に施肥' ? 'low' : null;
            $repotting['urgency'] = null;

            $urgency = $watering['urgency'] ?? $movement['urgency'] ?? $fertilizing['urgency'];
            $items[] = [
                'plant' => $plant->only(['id', 'name', 'category']),
                'zone' => $zone === null ? null : $zone->only(['id', 'name']) + ['environment' => $zone->getAttribute('exposure')],
                'urgency' => $urgency,
                'proposals' => compact('watering', 'fertilizing', 'repotting', 'movement'),
            ];
        }

        usort($items, fn (array $left, array $right): int => $this->sortKey($left) <=> $this->sortKey($right));

        return ['as_of' => $now->toIso8601String(), 'items' => $items];
    }

    private function sortKey(array $item): array
    {
        $rank = match ($item['urgency']) {
            'high' => 0,
            'medium' => 1,
            'low' => 2,
            default => 3,
        };
        $dates = [];
        foreach ($item['proposals'] as $proposal) {
            if ($proposal['urgency'] === $item['urgency'] && $proposal['due_on'] !== null) {
                $dates[] = $proposal['due_on'];
            }
        }

        return [$rank, $dates === [], $dates === [] ? null : min($dates), $item['plant']['id']];
    }
}
