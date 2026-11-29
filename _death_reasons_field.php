<?php
/**
 * Grouped breakdown of died seedlings by cause of death.
 *
 * Shared by the technician monitoring form and the edit-report form. Included
 * with $dr_prefix set (e.g. 'dr', 'edr') so two copies can coexist on a page.
 *
 * Each row is one cause plus how many seedlings died from it. Rows for the same
 * cause are merged by the server, so the form warns about a repeat as soon as
 * it is picked rather than silently storing two rows.
 */
if (!isset($dr_prefix) || !is_string($dr_prefix)) {
    $dr_prefix = 'dr';
}
$dr_options = deathReasonOptions();
$dr_js_prefix = htmlspecialchars($dr_prefix, ENT_QUOTES);
?>
<div class="col-md-12">
    <label class="form-label">
        <i class="bi bi-emoji-frown"></i> Died Seedlings by Cause
    </label>
    <div class="border rounded-3 p-3 bg-light"
         id="<?php echo $dr_js_prefix; ?>_box"
         data-prefix="<?php echo $dr_js_prefix; ?>">
        <div class="small text-muted mb-2">
            Split the total you entered above into one line per cause. The lines must add up
            to exactly the <strong>Died Seedlings</strong> total.
        </div>

        <div id="<?php echo $dr_js_prefix; ?>_rows"></div>

        <p id="<?php echo $dr_js_prefix; ?>_empty" class="text-muted small mb-2 d-none">
            No cause lines yet.
        </p>

        <button type="button" id="<?php echo $dr_js_prefix; ?>_add" class="btn btn-sm btn-outline-success">
            <i class="bi bi-plus-lg me-1"></i>Add Cause
        </button>

        <div class="mt-2 small" id="<?php echo $dr_js_prefix; ?>_status"></div>

        <div class="<?php echo $dr_js_prefix; ?>_other_wrap mt-2 d-none">
            <label class="form-label small mb-1">Describe the other cause</label>
            <input type="text"
                   class="form-control form-control-sm dr-other-input"
                   name="death_reason_other"
                   maxlength="255"
                   placeholder="Type the other cause of death...">
        </div>
    </div>
</div>
<script>
<?php $dr_script_prefix = $dr_js_prefix; ?>
<?php
// The list is injected into a <script> block, so quotes, angle brackets and
// ampersands are hex-escaped; nothing from the option text can close the tag.
$dr_script_options = json_encode(
    array_values($dr_options),
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
?>
(function () {
    var box = document.getElementById('<?php echo $dr_script_prefix; ?>_box');
    if (!box) { return; }

    var rowsEl = document.getElementById('<?php echo $dr_script_prefix; ?>_rows');
    var emptyEl = document.getElementById('<?php echo $dr_script_prefix; ?>_empty');
    var addBtn = document.getElementById('<?php echo $dr_script_prefix; ?>_add');
    var statusEl = document.getElementById('<?php echo $dr_script_prefix; ?>_status');
    var otherWrap = box.querySelector('.<?php echo $dr_script_prefix; ?>_other_wrap');
    var otherInput = box.querySelector('.dr-other-input');
    var OPTIONS = <?php echo $dr_script_options; ?>;

    function escapeHtml(value) {
        return String(value === undefined || value === null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function renderRows(lines) {
        rowsEl.innerHTML = '';
        if (!lines.length) {
            emptyEl.classList.remove('d-none');
            return;
        }
        emptyEl.classList.add('d-none');

        lines.forEach(function (line, index) {
            var tr = document.createElement('div');
            tr.className = 'row g-2 align-items-center mb-2 dr-line';

            var options = '<option value="">-- Choose a cause --</option>';
            OPTIONS.forEach(function (option) {
                options += '<option value="' + escapeHtml(option) + '"'
                    + (option === line.reason ? ' selected' : '')
                    + '>' + escapeHtml(option) + '</option>';
            });

            // The name attributes are what the server reads, so they are fixed
            // here rather than generated per row; PHP folds the two parallel
            // arrays back into pairs by position.
            tr.innerHTML =
                '<div class="col-7"><select class="form-select form-select-sm dr-reason"'
                + ' name="death_group_reason[]" aria-label="Cause of death">' + options + '</select></div>'
                + '<div class="col-4"><input type="number" class="form-control form-control-sm dr-qty" min="0" step="1"'
                + ' name="death_group_qty[]"'
                + ' value="' + escapeHtml(line.quantity) + '" placeholder="0" aria-label="Seedlings lost to this cause"></div>'
                + '<div class="col-1 text-end"><button type="button" class="btn btn-sm btn-outline-danger dr-remove"'
                + ' title="Remove this cause" aria-label="Remove this cause">&times;</button></div>';

            rowsEl.appendChild(tr);
        });

        rowsEl.querySelectorAll('.dr-reason').forEach(function (select) {
            select.addEventListener('change', function () {
                var index = Array.prototype.indexOf.call(rowsEl.children, select.closest('.dr-line'));
                lines[index].reason = select.value;
                syncOther();
                validate();
            });
        });
        rowsEl.querySelectorAll('.dr-qty').forEach(function (input) {
            input.addEventListener('input', function () {
                var index = Array.prototype.indexOf.call(rowsEl.children, input.closest('.dr-line'));
                lines[index].quantity = input.value;
                validate();
            });
        });
        rowsEl.querySelectorAll('.dr-remove').forEach(function (button) {
            button.addEventListener('click', function () {
                var index = Array.prototype.indexOf.call(rowsEl.children, button.closest('.dr-line'));
                lines.splice(index, 1);
                renderRows(lines);
                validate();
            });
        });
    }

    // The free-text box follows whether any line picked "Other".
    function syncOther() {
        var usesOther = Array.prototype.some.call(rowsEl.querySelectorAll('.dr-reason'), function (select) {
            return select.value === 'Other';
        });
        otherWrap.classList.toggle('d-none', !usesOther);
        if (!usesOther && otherInput) { otherInput.value = ''; }
    }

    // Returns the current lines so the page can compare them with the total.
    function currentLines() {
        return Array.prototype.map.call(rowsEl.querySelectorAll('.dr-line'), function (tr) {
            return {
                reason: tr.querySelector('.dr-reason').value,
                quantity: tr.querySelector('.dr-qty').value
            };
        });
    }

    function sumOf(lines) {
        return lines.reduce(function (sum, line) {
            return sum + (parseInt(line.quantity, 10) || 0);
        }, 0);
    }

    // Warns about a cause used twice; the server merges those rows, so the
    // form says so instead of letting the technician think it saved separately.
    // Uses an array rather than an object so a cause literally named
    // "constructor" or "__proto__" cannot be mistaken for an inherited key.
    function duplicatesIn(lines) {
        var seen = [];
        var dupes = [];
        lines.forEach(function (line) {
            if (!line.reason) { return; }
            if (seen.indexOf(line.reason) !== -1) {
                if (dupes.indexOf(line.reason) === -1) { dupes.push(line.reason); }
            } else {
                seen.push(line.reason);
            }
        });
        return dupes;
    }

    /* expectedTotal of null skips the total comparison (e.g. before a Died
     * Seedlings figure exists) but still reports duplicates and blank causes. */
    function validate(expectedTotal) {
        var lines = currentLines();
        var messages = [];
        var dupes = duplicatesIn(lines);
        var blank = lines.filter(function (line) { return !line.reason; }).length;
        var sum = sumOf(lines);

        if (lines.length === 0) {
            statusEl.className = 'small text-muted';
            statusEl.innerHTML = expectedTotal > 0
                ? 'No cause lines yet — add one for each cause.'
                : 'No cause lines yet.';
            return false;
        }

        if (dupes.length) {
            messages.push('Used more than once, will be merged into one line: ' + dupes.join(', ') + '.');
        }
        if (blank > 0) {
            messages.push(blank + ' line' + (blank > 1 ? 's still need' : ' still needs') + ' a cause.');
        }
        if (expectedTotal !== null && expectedTotal !== undefined && sum !== expectedTotal) {
            messages.push('Breakdown is ' + sum + ' but Died Seedlings is ' + expectedTotal
                + ' — they must match exactly.');
        }

        var ok = messages.length === 0;
        statusEl.className = 'small ' + (ok ? 'text-success' : 'text-danger');
        statusEl.innerHTML = ok
            ? '<i class="bi bi-check-lg me-1"></i>Breakdown of ' + sum + ' matches the total.'
            : '<i class="bi bi-exclamation-triangle me-1"></i>' + messages.join(' ');
        return ok;
    }

    // Called by the page whenever the Died Seedlings total changes.
    box._validateDeathReasons = function (expectedTotal) {
        return validate(expectedTotal);
    };
    box._deathReasonLines = currentLines;

    addBtn.addEventListener('click', function () {
        var lines = currentLines();
        lines.push({ reason: '', quantity: '' });
        renderRows(lines);
        validate(null);
    });

    box._resetDeathReasons = function () {
        renderRows([]);
        if (otherInput) { otherInput.value = ''; }
        otherWrap.classList.add('d-none');
        validate(null);
    };

    box._setDeathReasons = function (json) {
        var lines = [];
        var otherText = '';
        try {
            var parsed = JSON.parse(json || 'null');
            if (parsed && Array.isArray(parsed.groups) && parsed.groups.length) {
                lines = parsed.groups.map(function (g) {
                    return { reason: String(g.reason || ''), quantity: (g.quantity === undefined || g.quantity === null) ? '' : String(g.quantity) };
                });
            } else if (parsed && Array.isArray(parsed.causes)) {
                // Record saved before the breakdown existed: keep the causes,
                // with the quantity left for the technician to fill in.
                lines = parsed.causes.map(function (cause) {
                    return { reason: String(cause || ''), quantity: '' };
                });
            }
            if (parsed && parsed.other) { otherText = String(parsed.other); }
        } catch (e) { /* legacy free-text reads as no breakdown */ }

        renderRows(lines);
        if (otherInput) { otherInput.value = otherText; }
        syncOther();
        validate(null);
    };
})();
</script>