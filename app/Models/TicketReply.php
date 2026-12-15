<?php
namespace App\Models;
use App\Models\Concerns\HasAttachmentPaths;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class TicketReply extends Model {
    use HasAttachmentPaths;
    use HasFactory;

    protected $fillable = ["ticket_id", "client_id", "contact_id", "message", "admin", "attachment", "rating", "editor", "edited_at", "removed_at", "original_message"];

    protected function casts(): array
    {
        return ['edited_at' => 'datetime', 'removed_at' => 'datetime'];
    }

    /** The texts this reply had before each edit, newest first. */
    public function revisions() { return $this->hasMany(TicketMessageRevision::class)->latest('id'); }
    public function ticket() { return $this->belongsTo(Ticket::class); }
}
