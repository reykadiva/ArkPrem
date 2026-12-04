(function () {
    var areas = document.querySelectorAll('textarea[data-counter]');

    areas.forEach(function (area) {
        var hint = area.parentElement.querySelector('[data-count]');
        var wrap = area.parentElement.querySelector('.hint');
        var preview = document.querySelector('[data-preview]');
        var limit = 280;

        var channelBoxes = document.querySelectorAll('input[name="channels[]"]');
        function activeLimit() {
            var hasX = false;
            channelBoxes.forEach(function (box) {
                if (box.checked && box.value === 'x') {
                    hasX = true;
                }
            });
            return hasX ? 280 : 500;
        }

        function update() {
            limit = activeLimit();
            var length = Array.from(area.value).length;
            if (hint) {
                hint.textContent = length + ' dari ' + limit;
            }
            if (wrap) {
                wrap.classList.toggle('over', length > limit);
            }
            if (preview) {
                preview.textContent = area.value || 'tulis caption-nya di sini';
            }
        }

        area.addEventListener('input', update);
        channelBoxes.forEach(function (box) {
            box.addEventListener('change', update);
        });
        update();
    });

    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.getAttribute('data-confirm'))) {
                event.preventDefault();
            }
        });
    });

    document.querySelectorAll('form').forEach(function (form) {
        var mirrors = form.querySelectorAll('[data-mirror]');
        if (!mirrors.length) {
            return;
        }
        form.addEventListener('submit', function () {
            mirrors.forEach(function (hidden) {
                var source = document.querySelector('#settings-form [name="' + hidden.getAttribute('data-mirror') + '"]');
                if (source) {
                    hidden.value = source.value;
                }
            });
        });
    });
})();
