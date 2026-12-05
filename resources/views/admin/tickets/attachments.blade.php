{{-- Download links for the files on one message; $url turns a file index into its address. --}}
<div style="margin-top:8px;padding-top:8px;border-top:1px solid #eee;display:flex;flex-direction:column;gap:4px;font-size:12px;">
    @foreach($paths as $index => $path)
    <a href="{{ $url($index) }}" style="color:#337ab7;"><i class="fas fa-paperclip"></i> {{ __('client.tickets.download_attachment') }}: {{ basename($path) }}</a>
    @endforeach
</div>
