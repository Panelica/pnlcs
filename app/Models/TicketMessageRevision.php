<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The text a ticket message had before an edit (#559). */
class TicketMessageRevision extends Model
{
    protected $fillable = ['ticket_id', 'ticket_reply_id', 'message', 'editor'];
}
