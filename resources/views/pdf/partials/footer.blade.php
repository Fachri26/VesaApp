<div class="pdf-footer">
    {{ $view['profile']['name'] }}
    @if (!empty($view['document']['number']))
        &middot; {{ $view['title'] }} {{ $view['document']['number'] }}
    @endif
</div>
