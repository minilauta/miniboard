/**
 * Sodane plugin: votes on a post when its button is clicked, the buttons of the post show the new vote count.
 *
 * NOTE: one listener on the document, so the buttons of replies added by the thread auto update work too.
 */
(function() {
    document.addEventListener('click', function(event) {
        const button = event.target.closest ? event.target.closest('a.sodane') : null;
        if (button == null) {
            return;
        }

        event.preventDefault();
        if (button.dataset.busy === '1') {
            return;
        }
        button.dataset.busy = '1';

        const board_id = button.dataset.board_id;
        const id = button.dataset.id;
        const body = new URLSearchParams();
        const csrf_input = document.querySelector('input[name="csrf_token"]');
        if (csrf_input != null) {
            body.append('csrf_token', csrf_input.value);
        }

        fetch('/' + board_id + '/' + id + '/sodane', {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
        })
            .then((response) => response.json().then((data) => ({ ok: response.ok, data: data })))
            .then((result) => {
                if (!result.ok) {
                    window.alert(result.data.error_message || 'sodane: vote failed');
                    return;
                }

                document.querySelectorAll('a.sodane').forEach((element) => {
                    if (element.dataset.board_id === board_id && element.dataset.id === id) {
                        element.textContent = result.data.label;
                        element.classList.add('sodane-voted');
                    }
                });
            })
            .catch((error) => {
                window.alert('sodane: vote failed: ' + error);
            })
            .finally(() => {
                delete button.dataset.busy;
            });
    });
})();
