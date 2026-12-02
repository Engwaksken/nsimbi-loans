<?php
declare(strict_types=1);

/*
 * Shared pieces for "tick several rows, delete them" on admin list pages
 * (assets/js/bulk-delete.js is the browser side). Each page keeps its own
 * rules for what may be deleted; these only read the ticked ids, guard the
 * request and word the result.
 */

const BULK_DELETE_MAX = 500;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/** The session token that bulk-delete forms send back. */
function bulk_csrf(): string
{
    if (empty($_SESSION['bulk_csrf'])) {
        $_SESSION['bulk_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['bulk_csrf'];
}

function bulk_csrf_ok(): bool
{
    return !empty($_SESSION['bulk_csrf'])
        && hash_equals((string)$_SESSION['bulk_csrf'], (string)($_POST['bulk_csrf'] ?? ''));
}

/** The hidden fields a bulk-delete form needs. */
function bulk_hidden_fields(): string
{
    return '<input type="hidden" name="action" value="bulk_delete">'
        . '<input type="hidden" name="bulk_csrf" value="' . htmlspecialchars(bulk_csrf(), ENT_QUOTES, 'UTF-8') . '">';
}

/** The bar shown above a table while rows are ticked. */
function bulk_bar(string $label = 'Delete selected'): string
{
    return '<div class="bulk-bar" data-bulk-bar hidden>'
        . '<span><i class="fas fa-check-square me-1"></i><strong data-bulk-count></strong> selected</span>'
        . '<span class="bulk-actions">'
        . '<button type="button" class="btn btn-sm btn-light" data-bulk-clear>Clear</button>'
        . '<button type="submit" class="btn btn-sm btn-danger"><i class="fas fa-trash me-1"></i>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</button>'
        . '</span></div>';
}

/**
 * The whole bulk-delete form (hidden fields + bar); place it above the table.
 * $extra is more hidden-field HTML, e.g. a page's own CSRF token.
 */
function bulk_form(string $formId, string $action, string $noun, string $nouns, string $note = '', bool $ajax = false, string $extra = ''): string
{
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return '<form method="post" action="' . $e($action) . '" id="' . $e($formId) . '" data-bulk-form'
        . ' data-bulk-noun="' . $e($noun) . '" data-bulk-nouns="' . $e($nouns) . '"'
        . ($note !== '' ? ' data-bulk-note="' . $e($note) . '"' : '')
        . ($ajax ? ' data-bulk-ajax' : '') . '>'
        . bulk_hidden_fields() . $extra . bulk_bar()
        . '</form>';
}

/** Header cell with the "select all" box for the form with this id. */
function bulk_th(string $formId): string
{
    $id = htmlspecialchars($formId, ENT_QUOTES, 'UTF-8');
    return '<th class="bulk-col"><input type="checkbox" data-bulk-all="' . $id . '" aria-label="Select all rows"></th>';
}

/** Row cell with the tick box for one record (an empty cell when it can't be deleted). */
function bulk_td(string $formId, int $id, string $label = '', bool $allowed = true): string
{
    if (!$allowed) {
        return '<td class="bulk-col"></td>';
    }
    $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    return '<td class="bulk-col"><input type="checkbox" name="ids[]" value="' . $id . '" form="' . $e($formId) . '"'
        . ' aria-label="' . $e('Select ' . ($label !== '' ? $label : '#' . $id)) . '"></td>';
}

/** The ticked ids: unique, positive, at most BULK_DELETE_MAX. */
function bulk_ids(): array
{
    $raw = $_POST['ids'] ?? [];
    if (!is_array($raw)) {
        return [];
    }
    $ids = [];
    foreach ($raw as $value) {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id !== false) {
            $ids[$id] = $id;
        }
    }
    return array_slice(array_values($ids), 0, BULK_DELETE_MAX);
}

/**
 * "3 clients deleted. 2 not deleted: Jane Doe (has loans); ..."
 *
 * @param string[] $skipped one "Name (reason)" per record left in place
 */
function bulk_summary(int $deleted, array $skipped, string $noun, string $nouns): string
{
    $parts = [];
    if ($deleted > 0 || !$skipped) {
        $parts[] = $deleted . ' ' . ($deleted === 1 ? $noun : $nouns) . ' deleted.';
    }
    if ($skipped) {
        $shown = array_slice($skipped, 0, 5);
        $more = count($skipped) - count($shown);
        $parts[] = count($skipped) . ' not deleted: ' . implode('; ', $shown)
            . ($more > 0 ? '; and ' . $more . ' more' : '') . '.';
    }
    return implode(' ', $parts);
}
