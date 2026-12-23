@include('errors.layout', [
    'code' => '403',
    'title' => 'You cannot open this page',
    'message' => 'Your role does not include this. Ask an owner or admin of the team if you need it.',
])
