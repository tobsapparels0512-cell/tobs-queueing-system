<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Shuttle Queue') · Shuttle Queue</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body>
    <header class="site-header">
        <a class="brand" href="{{ route('shuttle-log.index') }}">🏸 Shuttle Queue</a>
        <nav aria-label="Main navigation">
            <a href="{{ route('shuttle-log.index') }}">Shuttle log</a>
            @if (session('admin_authenticated'))
                <a href="{{ route('admin.queue') }}">Today’s courts</a>
                <a href="{{ route('admin.players') }}">Players</a>
                <a href="{{ route('admin.payments') }}">Payments</a>
                <form method="POST" action="{{ route('admin.logout') }}" class="inline-form">
                    @csrf
                    <button class="nav-button" type="submit">Log out</button>
                </form>
            @else
                <a href="{{ route('admin.login') }}">Admin login</a>
            @endif
        </nav>
    </header>
    <main class="container">
        @yield('content')
    </main>
    <footer class="site-footer">Queue status resets each calendar day. Game and shuttle history stays in the log.</footer>
    <dialog class="app-modal" id="app-modal" aria-labelledby="app-modal-title" aria-describedby="app-modal-message app-modal-players"
        @if (session('popup_notification'))
            data-flash-title="Shuttle added" data-flash-message="{{ session('popup_notification') }}"
        @elseif ($errors->any())
            data-flash-title="Please check the following" data-flash-message="{{ implode("\n", $errors->all()) }}"
        @elseif (session('success'))
            data-flash-title="Success" data-flash-message="{{ session('success') }}"
        @elseif (session('notice'))
            data-flash-title="Notice" data-flash-message="{{ session('notice') }}"
        @endif
    >
        <div class="modal-icon" aria-hidden="true">🏸</div>
        <h2 id="app-modal-title">Confirm action</h2>
        <p id="app-modal-message"></p>
        <ol class="modal-player-list" id="app-modal-players" hidden></ol>
        <div class="modal-actions">
            <button class="button secondary" id="app-modal-cancel" type="button">Cancel</button>
            <button class="button primary" id="app-modal-confirm" type="button">Continue</button>
        </div>
    </dialog>
    <script>
        const appModal = document.getElementById('app-modal');
        const appModalTitle = document.getElementById('app-modal-title');
        const appModalMessage = document.getElementById('app-modal-message');
        const appModalPlayers = document.getElementById('app-modal-players');
        const appModalCancel = document.getElementById('app-modal-cancel');
        const appModalConfirm = document.getElementById('app-modal-confirm');
        const scrollRestorationKey = 'shuttle-queue-notification-scroll';
        const savedScrollPosition = sessionStorage.getItem(scrollRestorationKey);
        sessionStorage.removeItem(scrollRestorationKey);
        let pendingForm = null;

        function rememberFormScroll() {
            sessionStorage.setItem(scrollRestorationKey, JSON.stringify({
                url: window.location.pathname + window.location.search,
                top: window.scrollY,
            }));
        }

        function restoreNotificationScroll() {
            if (!savedScrollPosition) {
                return;
            }

            const scrollPosition = JSON.parse(savedScrollPosition);

            if (scrollPosition.url !== window.location.pathname + window.location.search) {
                return;
            }

            window.scrollTo(0, scrollPosition.top);
            requestAnimationFrame(() => window.scrollTo(0, scrollPosition.top));
        }

        function openAppModal(title, message, confirmLabel, canCancel, players = []) {
            appModalTitle.textContent = title;
            appModalMessage.textContent = message;
            appModalConfirm.textContent = confirmLabel;
            appModalCancel.hidden = !canCancel;
            appModalPlayers.replaceChildren(...players.map((playerName) => {
                const player = document.createElement('li');
                player.textContent = playerName;

                return player;
            }));
            appModalPlayers.hidden = players.length === 0;
            appModal.showModal();
        }

        document.querySelectorAll('form[data-confirm-message]').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (form.dataset.confirmed === 'true') {
                    rememberFormScroll();
                    delete form.dataset.confirmed;

                    return;
                }

                event.preventDefault();
                pendingForm = form;
                const players = form.dataset.confirmPlayers
                    ? JSON.parse(form.dataset.confirmPlayers)
                    : [];
                openAppModal(
                    form.dataset.confirmTitle || 'Confirm court action',
                    form.dataset.confirmMessage,
                    form.dataset.confirmLabel || 'Continue',
                    true,
                    players,
                );
            });
        });

        document.querySelectorAll('form').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (!event.defaultPrevented && !form.hasAttribute('data-confirm-message')) {
                    rememberFormScroll();
                }
            });
        });

        document.querySelectorAll('[data-open-dialog]').forEach((button) => {
            button.addEventListener('click', () => {
                const dialog = document.getElementById(button.dataset.openDialog);

                if (dialog) {
                    dialog.showModal();
                }
            });
        });

        document.querySelectorAll('[data-close-dialog]').forEach((button) => {
            button.addEventListener('click', () => {
                const dialog = button.closest('dialog');

                if (dialog) {
                    dialog.close();
                }
            });
        });

        @if (old('queue_modal'))
            document.getElementById('quick-add-player-modal')?.showModal();
        @endif

        appModalCancel.addEventListener('click', () => appModal.close());
        appModalConfirm.addEventListener('click', () => {
            if (pendingForm === null) {
                appModal.close();

                return;
            }

            const form = pendingForm;
            pendingForm = null;
            form.dataset.confirmed = 'true';
            appModal.close();
            form.requestSubmit();
        });

        appModal.addEventListener('close', () => {
            pendingForm = null;
        });
        appModal.addEventListener('click', (event) => {
            if (event.target === appModal) {
                appModal.close();
            }
        });

        document.querySelectorAll('[data-court-fill-trigger]').forEach((button) => {
            button.addEventListener('click', () => {
                const form = button.closest('form');

                if (!form) {
                    return;
                }

                pendingForm = form;
                const players = form.dataset.confirmPlayers
                    ? JSON.parse(form.dataset.confirmPlayers)
                    : [];
                openAppModal(
                    form.dataset.confirmTitle,
                    form.dataset.confirmMessage,
                    form.dataset.confirmLabel,
                    true,
                    players,
                );
            });
        });

        function enablePlayerSearch(input, options, noResults) {
            if (!input || !noResults) {
                return;
            }

            input.addEventListener('input', () => {
                const query = input.value.trim().toLocaleLowerCase();
                let visibleCount = 0;

                options.forEach((option) => {
                    const matches = option.dataset.playerName.includes(query);
                    option.hidden = !matches;
                    visibleCount += matches ? 1 : 0;
                });

                noResults.hidden = visibleCount !== 0;
            });
        }

        enablePlayerSearch(
            document.getElementById('queue-player-search'),
            document.querySelectorAll('.queue-player-option'),
            document.getElementById('queue-player-no-results'),
        );

        enablePlayerSearch(
            document.getElementById('custom-player-search'),
            document.querySelectorAll('[data-custom-player-option]'),
            document.getElementById('custom-player-no-results'),
        );

        document.querySelectorAll('[data-matchup-search]').forEach((input) => {
            const matchupNumber = input.dataset.matchupSearch;
            const options = document.querySelectorAll(`[data-matchup-option="${matchupNumber}"]`);
            const noResults = document.getElementById(`matchup-player-no-results-${matchupNumber}`);
            const selectionCount = document.getElementById(`matchup-selection-count-${matchupNumber}`);
            const checkboxes = Array.from(options).map((option) => option.querySelector('input[type="checkbox"]'));

            enablePlayerSearch(input, options, noResults);

            const updateMatchupSelection = () => {
                const selectedCount = checkboxes.filter((checkbox) => checkbox.checked).length;

                selectionCount.textContent = `${selectedCount} of 4 players selected`;
                checkboxes.forEach((checkbox) => {
                    checkbox.disabled = selectedCount === 4 && !checkbox.checked;
                });
            };

            checkboxes.forEach((checkbox) => {
                checkbox.addEventListener('change', updateMatchupSelection);
            });
            updateMatchupSelection();
        });

        if (appModal.dataset.flashMessage) {
            restoreNotificationScroll();
            openAppModal(appModal.dataset.flashTitle, appModal.dataset.flashMessage, 'Got it', false);
            requestAnimationFrame(restoreNotificationScroll);
        }
    </script>
</body>
</html>
