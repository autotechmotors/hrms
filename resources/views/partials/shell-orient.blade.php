<script>
(function () {
    var root = document.documentElement;
    var last = '';

    function phoneDevice() {
        var sw = window.screen && screen.width ? screen.width : window.innerWidth;
        var sh = window.screen && screen.height ? screen.height : window.innerHeight;
        var shortSide = Math.min(sw, sh);
        var touch = (navigator.maxTouchPoints || 0) > 0
            || window.matchMedia('(pointer: coarse)').matches
            || window.matchMedia('(hover: none)').matches;
        return touch && shortSide > 0 && shortSide <= 540;
    }

    function portrait() {
        var sw = window.screen && screen.width ? screen.width : window.innerWidth;
        var sh = window.screen && screen.height ? screen.height : window.innerHeight;
        var dimsPortrait = sh >= sw;
        var type = window.screen && screen.orientation && screen.orientation.type;
        if (type) {
            var apiPortrait = String(type).indexOf('portrait') === 0;
            return apiPortrait === dimsPortrait ? apiPortrait : dimsPortrait;
        }
        if (typeof window.orientation === 'number') {
            return Math.abs(window.orientation) % 180 !== 90;
        }
        return dimsPortrait;
    }

    function apply() {
        var next = 'desk';
        if (phoneDevice()) {
            next = portrait() ? 'phone' : 'land';
        }
        root.setAttribute('data-shell', next);
        window.hrmsShell = next;
        if (last && last !== next) {
            if (document.body) {
                document.body.classList.remove('mo');
            }
            window.dispatchEvent(new Event('resize'));
            window.dispatchEvent(new CustomEvent('hrms:shell', { detail: next }));
        }
        last = next;
    }

    window.hrmsPhoneUi = function () {
        return root.getAttribute('data-shell') === 'phone';
    };
    window.hrmsDesktopShell = function () {
        var shell = root.getAttribute('data-shell');
        if (shell === 'phone') {
            return false;
        }
        if (shell === 'land') {
            return true;
        }
        return window.innerWidth > 900;
    };

    apply();
    window.addEventListener('orientationchange', function () {
        window.setTimeout(apply, 60);
    });
    window.addEventListener('resize', apply);
    if (window.screen && screen.orientation && screen.orientation.addEventListener) {
        screen.orientation.addEventListener('change', apply);
    }
})();
</script>
