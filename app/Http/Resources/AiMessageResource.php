<?php

namespace App\Http\Resources;

use App\Models\AiAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AiMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'role' => $this->role,
            'content' => $this->content,
            'attachment_url' => $this->attachment_url,
            'cards' => $this->cardsWithState(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * The reply's cards; an action card carries its live state (pending,
     * done with the job it made, failed with why, expired).
     *
     * @return list<array<string, mixed>>
     */
    private function cardsWithState(): array
    {
        $cards = $this->resource->cards();
        $ids = array_values(array_filter(array_column($cards, 'action_id')));
        $actions = $ids ? AiAction::whereIn('id', $ids)->get()->keyBy('id') : collect();

        return array_map(function (array $card) use ($actions) {
            $a = isset($card['action_id']) ? $actions->get($card['action_id']) : null;
            if ($a) {
                $card['status'] = $a->displayStatus();
                $card['result'] = $a->result;
            }

            return $card;
        }, $cards);
    }
}
