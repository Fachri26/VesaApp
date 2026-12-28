<div class="pdf-footer">
    {{ $view['profile']['name'] }}
    @if (!empty($view['document']['number']))
        <span class="dj-dot">&middot;</span> {{ $view['title'] }} {{ $view['document']['number'] }}
    @endif
</div>
