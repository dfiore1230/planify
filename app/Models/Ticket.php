<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Utils\UrlUtils;
use App\Utils\MarkdownUtils;
use Illuminate\Support\Facades\DB;
class Ticket extends Model
{
    use HasFactory;

    protected $fillable = [
        'event_id',
        'type',
        'quantity',
        'sold',
        'price',
        'description',
    ];    

    public function sales()
    {
        return $this->hasMany(Sale::class);
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function updateSold($date, $quantity)
    {
        DB::transaction(function () use ($date, $quantity) {
            $ticket = static::query()->lockForUpdate()->findOrFail($this->getKey());
            $sold = $ticket->sold ? json_decode($ticket->sold, true, 512, JSON_THROW_ON_ERROR) : [];
            $sold[$date] = ($sold[$date] ?? 0) + $quantity;
            $ticket->sold = json_encode($sold, JSON_THROW_ON_ERROR);
            $ticket->save();
            $this->sold = $ticket->sold;
            $this->syncOriginalAttribute('sold');
        }, 3);
    }

    public function toData($date = null)
    {
        $data = [];
        $data['id'] = UrlUtils::encodeId($this->id);
        $data['event_id'] = UrlUtils::encodeId($this->event_id);
        $data['type'] = $this->type;
        $data['quantity'] = $this->quantity;
        $data['price'] = $this->price;
        $data['description'] = $this->description;

        $sold = $this->sold ? json_decode($this->sold, true) : [];
        $sold = $sold[$date] ?? 0;
        
        // Handle combined mode logic
        if ($this->event && $this->event->total_tickets_mode === 'combined' && $this->event->hasSameTicketQuantities()) {
            $totalSold = $this->event->tickets->sum(function($ticket) use ($date) {
                $ticketSold = $ticket->sold ? json_decode($ticket->sold, true) : [];
                return $ticketSold[$date] ?? 0;
            });
            // In combined mode, the total quantity is the same as individual quantity
            $totalQuantity = $this->event->getSameTicketQuantity();
            $data['quantity'] = $totalQuantity > 0 ? max(0, min(20, $totalQuantity - $totalSold)) : 20;
        } else {
            $data['quantity'] = $this->quantity > 0 ? max(0, min(20, $this->quantity - $sold)) : 20;
        }

        return $data;
    }
}
  