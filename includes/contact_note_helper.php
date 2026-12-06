<?php

/*
 * Optional Note for a customer or vendor/supplier: a switch (off by default) on the
 * Add / Edit form shows the note box; a saved note shows under the name on the list.
 */

function ensure_contact_note_column($conn, $table, $column)
{
    static $done = [];
    $allowed = ['customers' => 'customer_note', 'suppliers' => 'supplier_note'];
    if (($allowed[$table] ?? '') !== $column || isset($done[$table])) return;
    $done[$table] = true;
    $result = mysqli_query($conn, "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'");
    if ($result && mysqli_num_rows($result) === 0) {
        mysqli_query($conn, "ALTER TABLE `{$table}` ADD COLUMN `{$column}` TEXT NULL AFTER address");
    }
}

// The Note switch and its box ($column is the field name, e.g. customer_note).
function contact_note_field_html($column, $note, $placeholder)
{
    $note = trim((string)$note);
    $on = $note !== '';
    $toggle_id = $column . '_enabled';
    ob_start();
    ?>
    <div class="form-group mb-2">
        <div class="custom-control custom-switch">
            <input type="checkbox" class="custom-control-input contact-note-toggle" id="<?= htmlspecialchars($toggle_id); ?>" name="<?= htmlspecialchars($toggle_id); ?>" value="1" data-note-box="<?= htmlspecialchars($column); ?>" <?= $on ? 'checked' : ''; ?>>
            <label class="custom-control-label" for="<?= htmlspecialchars($toggle_id); ?>">Note</label>
        </div>
        <textarea name="<?= htmlspecialchars($column); ?>" id="<?= htmlspecialchars($column); ?>" class="form-control mt-2<?= $on ? '' : ' d-none'; ?>" rows="2" maxlength="1000" placeholder="<?= htmlspecialchars($placeholder); ?>"<?= $on ? '' : ' disabled'; ?>><?= htmlspecialchars($note); ?></textarea>
    </div>
    <script>
    (function () {
        var toggle = document.getElementById(<?= json_encode($toggle_id); ?>);
        var box = document.getElementById(toggle.getAttribute('data-note-box'));
        // Also run after a form reset (the page sends a change event then).
        toggle.addEventListener('change', function (event) {
            box.classList.toggle('d-none', !toggle.checked);
            box.disabled = !toggle.checked;
            if (toggle.checked && event.isTrusted) box.focus();
        });
    })();
    </script>
    <?php
    return ob_get_clean();
}

// The note to save: empty when the Note switch is off.
function contact_note_from_post($column)
{
    return !empty($_POST[$column . '_enabled']) ? trim((string)($_POST[$column] ?? '')) : '';
}

// "Note: ..." in small text under the name on a list ('' when there is no note).
function contact_note_list_html($note)
{
    $note = trim((string)$note);
    return $note === '' ? '' : '<small class="d-block text-muted" style="white-space:pre-line">Note: ' . htmlspecialchars($note) . '</small>';
}
