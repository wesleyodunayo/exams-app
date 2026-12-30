{{-- Light or dark before the page paints, so it never flashes: the choice saved in this browser, else the device's setting. The switch is x-theme-switch. --}}
<script>
    (function () {
        var choice = null;
        try { choice = localStorage.getItem('ems-theme'); } catch (e) {}
        var dark = choice === 'dark' || (choice !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
        document.documentElement.classList.toggle('dark', dark);
    })();
</script>
