{{-- Reloads the page after window.lifnaAutoRefreshSeconds, where a page has set it. --}}
<script>
    if (window.lifnaAutoRefreshSeconds) window.lifnaWhenAwake(() => location.reload(), window.lifnaAutoRefreshSeconds * 1000);
</script>
