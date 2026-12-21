@switch($source)
    @case('access')
    @case('error')
        @include('environments.partials.server-log-content')
    @break

    @case('cron')
        @include('environments.partials.cron-log-content')
    @break

    @case('deploy')
        @include('environments.partials.deploy-log-content')
    @break

    @default
        @include('environments.partials.drupal-logs-content', compact('site', 'env', 'result', 'entries', 'groups', 'installPending'))
@endswitch
