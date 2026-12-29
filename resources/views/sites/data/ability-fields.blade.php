{{-- The two permissions that change an environment. Neither is ever on unless someone chose it. --}}
<x-lifna::checkbox :id="$prefix . '-ability-push'" name="abilities[]" value="push" label="Push" :checked="in_array('push', $granted, true)" :description="'Replace the database and public files of ' .
    $environmentName .
    ' with yours.' .
    ($selectedEnvironment->isProduction() ? ' Production also stays locked until its owner opens it for an hour.' : '')" />
<x-lifna::checkbox :id="$prefix . '-ability-lifecycle'" name="abilities[]" value="lifecycle" label="Start and pause" :checked="in_array('lifecycle', $granted, true)" :description="'Start or pause ' .
    $environmentName .
    ' from your computer.' .
    ($selectedEnvironment->isProduction() ? ' Pausing it takes the live site offline.' : '')" />
