<?php

namespace App\Http\Resources;

use App\Services\BookImages;
use App\Services\Circulation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

class BookResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user('sanctum');
        $admin = $viewer?->role === 'admin';
        $contributor = $viewer && (int) $this->contributor_id === $viewer->id;
        $holder = $viewer && (int) $this->holder_id === $viewer->id;
        $images = [];
        foreach (['cover', 'copyright', 'condition'] as $kind) {
            $images[$kind] = $this->{$kind.'_path'}
                ? URL::temporarySignedRoute('api.books.image', now()->addMinutes(15), ['id' => $this->id, 'kind' => $kind])
                : null;
        }

        return [
            'condition_photos' => array_map(fn (string $path): array => [
                'id' => hash('sha256', $path),
                'url' => URL::temporarySignedRoute('api.books.image', now()->addMinutes(15), ['id' => $this->id, 'kind' => 'condition', 'photo' => hash('sha256', $path)]),
            ], BookImages::paths($this->resource)),
            'id' => $this->id, 'code' => $this->code, 'title' => $this->title, 'author' => $this->author,
            'publisher' => $this->publisher, 'year' => $this->year, 'isbn' => $this->isbn,
            'condition' => $this->condition, 'description' => $this->description,
            'status' => $this->status, 'rejection_reason' => $admin || $contributor ? $this->rejection_reason : null,
            'is_lendable' => (bool) $this->is_lendable,
            'is_available' => Circulation::isAvailable($this->resource) && (! $this->holder_id || ($this->handover_opens_at && $this->handover_closes_at)),
            'is_holder' => $holder, 'is_contributor' => $contributor, 'images' => $images,
            'contributor' => $admin || $contributor ? ['id' => $this->contributor_id, 'name' => $this->contributor_name, 'student_code' => $this->contributor_code] : null,
            'location' => [
                'type' => $this->holder_id ? 'student' : 'hub',
                'name' => $this->holder_id ? ($viewer ? $this->holder_name : 'Sinh viên đang giữ') : $this->hub_name,
                'campus' => $this->holder_id ? $this->handover_campus : $this->hub_campus,
                'detail' => $this->holder_id ? null : trim(($this->hub_address ?? '').' · '.($this->hub_location ?? ''), ' ·'),
                'contact' => $viewer ? ($this->holder_id ? $this->holder_contact : $this->hub_contact) : null,
                'opens_at' => $this->holder_id ? $this->handover_opens_at : $this->hub_opens_at,
                'closes_at' => $this->holder_id ? $this->handover_closes_at : $this->hub_closes_at,
            ],
            'reservation_id' => $viewer && (int) $this->reserved_user_id === $viewer->id ? $this->reservation_id : null,
            'reserved_until' => $this->reserved_until ? Carbon::parse($this->reserved_until)->toIso8601String() : null,
            'reserved_by_me' => $viewer && (int) $this->reserved_user_id === $viewer->id,
            'qr_state' => $this->applied_at ? 'applied' : ($this->qr_token ? 'generated' : 'missing'),
            'created_at' => Carbon::parse($this->created_at)->toIso8601String(),
            'applied_at' => $this->applied_at ? Carbon::parse($this->applied_at)->toIso8601String() : null,
            'received_at' => ($admin || $holder) && $this->holder_received_at ? Carbon::parse($this->holder_received_at)->toIso8601String() : null,
            'updated_at' => Carbon::parse($this->updated_at)->toIso8601String(),
        ];
    }
}
