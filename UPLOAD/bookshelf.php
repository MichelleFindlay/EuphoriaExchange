<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * The Booknook (book_lib.php): books to buy or borrow, shown as spines on shelves (grouped by
 * genre, owner or when they were added), or as a grid or a list. Hovering over or focusing a spine
 * shows its cover, author and status; on touch screens the first tap does (app.js), the second
 * opens it. Every view works without JavaScript, by keyboard and with a screen reader: each
 * spine is a link whose name says the title, author and status.
 */
require_member_if_locked();
if (!bookshelf_enabled()) {
    http_response_code(404);
    render_header('Not found');
    echo '<div class="empty">' . site_cat('page', '{Cat} may have knocked it off the table.', ['peek']) . '<h1>Page not found</h1><p><a href="./">Back to browsing</a></p></div>';
    render_footer();
    exit;
}
$viewer = current_user();
$member = $viewer && is_approved($viewer);

$view = isset(BOOK_SHELF_VIEWS[$_GET['view'] ?? '']) ? (string) $_GET['view'] : 'shelf';
$group = isset(BOOK_SHELF_GROUPS[$_GET['group'] ?? '']) ? (string) $_GET['group'] : 'genre';
$genres = enabled_categories()[BOOK_CATEGORY]['subs'] ?? [];
$filters = [
    'q' => input($_GET, 'q', 100),
    'avail' => isset(BOOK_AVAILABILITY[$_GET['avail'] ?? '']) ? (string) $_GET['avail'] : '',
    'genre' => isset($genres[$_GET['genre'] ?? '']) ? (string) $_GET['genre'] : '',
    'condition' => isset(CONDITIONS[$_GET['condition'] ?? '']) ? (string) $_GET['condition'] : '',
    'price_min' => price_filter_pence(input($_GET, 'price_min', 12)),
    'price_max' => price_filter_pence(input($_GET, 'price_max', 12)),
    'group' => $group,
    'owner' => max(0, (int) ($_GET['owner'] ?? 0)), // one member's or organisation's books
];
$books = $genres ? bookshelf_books($viewer, $filters) : [];
$more = count($books) > BOOK_SHELF_LIMIT;
$books = array_slice($books, 0, BOOK_SHELF_LIMIT);
$filtered = $filters['q'] !== '' || $filters['avail'] !== '' || $filters['genre'] !== '' || $filters['condition'] !== ''
    || $filters['price_min'] || $filters['price_max'] || $filters['owner'];
// Whose books, when showing one owner's: an organisation's name and page, or a member's.
$ownerShown = null;
if ($filters['owner']) {
    $ownerOrg = function_exists('organisation_for_account') ? organisation_for_account($filters['owner']) : null;
    $stmt = db()->prepare('SELECT display_name FROM users WHERE id = ? AND is_system = 0 AND is_banned = 0');
    $stmt->execute([$filters['owner']]);
    // Named only when it's public: an approved organisation, or a member.
    $ownerName = $ownerOrg ? ($ownerOrg['status'] === 'approved' ? $ownerOrg['name'] : false) : $stmt->fetchColumn();
    $ownerShown = $ownerName !== false && $ownerName !== null
        ? ['name' => (string) $ownerName, 'href' => $ownerOrg ? 'organisation?id=' . (int) $ownerOrg['id'] : 'member?id=' . $filters['owner']]
        : null;
}
// Organisations this member helps run can put books on the shelf too ("+ Add a book" asks for whom).
$bookOrgs = $member && function_exists('member_listing_organisations') ? member_listing_organisations((int) $viewer['id']) : [];
$addBookUrl = 'listing-form?cat=' . urlencode(BOOK_CATEGORY . '/other-books');

/** This page's address with some choices changed (empty values left out). */
$url = static function (array $change) use ($filters, $view, $group): string {
    $p = array_merge([
        'q' => $filters['q'], 'avail' => $filters['avail'], 'genre' => $filters['genre'], 'condition' => $filters['condition'],
        'price_min' => $filters['price_min'] ? rtrim(rtrim(number_format($filters['price_min'] / 100, 2, '.', ''), '0'), '.') : '',
        'price_max' => $filters['price_max'] ? rtrim(rtrim(number_format($filters['price_max'] / 100, 2, '.', ''), '0'), '.') : '',
        'group' => $group === 'genre' ? '' : $group, 'view' => $view === 'shelf' ? '' : $view,
        'owner' => $filters['owner'] ?: '',
    ], $change);
    $p = array_filter($p, static fn ($v): bool => $v !== '' && $v !== null);
    return 'bookshelf' . ($p ? '?' . http_build_query($p) : '');
};
$priceText = static fn (int $pence): string => $pence ? rtrim(rtrim(number_format($pence / 100, 2, '.', ''), '0'), '.') : '';
/** A book's author, if it has one. */
$authorOf = static fn (array $book): string => trim(listing_detail_values($book)['author'] ?? '');
$statusOf = static fn (array $book): string => book_status($book, $book['loan_due_on'] !== null ? (string) $book['loan_due_on'] : null);
/** The status in words for a book, e.g. "On loan, due back 12 Jan". */
$statusText = static function (array $book) use ($statusOf): string {
    $status = $statusOf($book);
    return BOOK_STATUSES[$status][0] . ($status === 'on_loan' ? ', due back ' . book_due_label((string) $book['loan_due_on']) : '');
};

render_header('Booknook');
?>
<div class="page-head">
    <h1>Booknook</h1>
    <?php if ($member): ?>
        <div class="page-head-actions">
            <?php if ($bookOrgs): ?>
                <details class="drafts-menu add-book-menu">
                    <summary class="button">+ Add a book</summary>
                    <div class="drafts-menu-panel">
                        <p class="hint">Whose book is it?</p>
                        <ul>
                            <li><a href="<?= e($addBookUrl) ?>"><span class="drafts-menu-title">Mine</span></a></li>
                            <?php foreach ($bookOrgs as $bookOrg): ?>
                                <li><a href="<?= e($addBookUrl . '&org=' . (int) $bookOrg['id']) ?>"><span class="drafts-menu-title"><?= e($bookOrg['name']) ?></span>
                                    <span class="hint">Listed by the organisation; requests go to its inbox</span></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </details>
            <?php else: ?>
                <a class="button" href="<?= e($addBookUrl) ?>">+ Add a book</a>
            <?php endif; ?>
            <a class="button ghost" href="loans">Your loans</a>
        </div>
    <?php endif; ?>
</div>
<p class="lede">Books from members to buy, borrow, or both. Choose a book to see its details, then buy it or ask to borrow it. Books you borrow go back to their owner by the date you agree.</p>

<?php if ($ownerShown): ?>
    <p class="flash flash-info">Showing books from <a href="<?= e($ownerShown['href']) ?>"><strong><?= e($ownerShown['name']) ?></strong></a>.
        <a href="<?= e($url(['owner' => ''])) ?>">Show everyone's books</a></p>
<?php endif; ?>
<form class="filters bookshelf-filters" method="get" action="bookshelf" role="search" aria-label="Search and filter books">
    <?php if ($view !== 'shelf'): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
    <?php if ($filters['owner']): ?><input type="hidden" name="owner" value="<?= (int) $filters['owner'] ?>"><?php endif; ?>
    <div class="shelf-field shelf-field-search">
        <label for="shelf-q">Search</label>
        <input id="shelf-q" name="q" type="search" value="<?= e($filters['q']) ?>" placeholder="Title, author or ISBN">
    </div>
    <div class="shelf-field">
        <label for="shelf-avail">Availability</label>
        <select id="shelf-avail" name="avail">
            <option value="">Any</option>
            <?php foreach (BOOK_AVAILABILITY as $key => $label): ?>
                <option value="<?= e($key) ?>" <?= $filters['avail'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="shelf-field">
        <label for="shelf-genre">Genre</label>
        <select id="shelf-genre" name="genre">
            <option value="">All genres</option>
            <?php foreach (book_genre_groups($genres) as $groupName => $groupGenres): ?>
                <optgroup label="<?= e($groupName) ?>">
                    <?php foreach ($groupGenres as $slug => $genre): ?>
                        <option value="<?= e($slug) ?>" <?= $filters['genre'] === $slug ? 'selected' : '' ?>><?= e($genre['name']) ?></option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="shelf-field">
        <label for="shelf-condition">Condition</label>
        <select id="shelf-condition" name="condition">
            <option value="">Any</option>
            <?php foreach (CONDITIONS as $key => $label): ?>
                <option value="<?= e($key) ?>" <?= $filters['condition'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="shelf-field shelf-field-price">
        <label for="shelf-price-min">Price (<?= e(config('currency')) ?>)</label>
        <span class="shelf-price-range"><input id="shelf-price-min" name="price_min" inputmode="decimal" value="<?= e($priceText($filters['price_min'])) ?>" placeholder="Min" aria-label="Lowest price">
            <span aria-hidden="true">to</span> <input id="shelf-price-max" name="price_max" inputmode="decimal" value="<?= e($priceText($filters['price_max'])) ?>" placeholder="Max" aria-label="Highest price"></span>
    </div>
    <div class="shelf-field">
        <label for="shelf-group">Shelves by</label>
        <select id="shelf-group" name="group">
            <?php foreach (BOOK_SHELF_GROUPS as $key => $label): ?>
                <option value="<?= e($key) ?>" <?= $group === $key ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="shelf-actions">
        <button type="submit" class="button">Show books</button>
        <?php if ($filtered): ?><a class="button ghost" href="<?= e($url(['q' => '', 'avail' => '', 'genre' => '', 'condition' => '', 'price_min' => '', 'price_max' => '', 'owner' => ''])) ?>">Clear filters</a><?php endif; ?>
    </div>
</form>

<div class="bookshelf-bar">
    <p class="meta" role="status"><?= count($books) ?><?= $more ? '+' : '' ?> <?= count($books) === 1 ? 'book' : 'books' ?><?= $filtered ? ' match' . (count($books) === 1 ? 'es' : '') : '' ?></p>
    <nav class="bookshelf-views" aria-label="View">
        <?php foreach (BOOK_SHELF_VIEWS as $key => $label): ?>
            <a href="<?= e($url(['view' => $key === 'shelf' ? '' : $key])) ?>"<?= $view === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</div>

<?php if ($member && in_array(BOOK_CATEGORY, muted_categories($viewer), true)): ?>
    <p class="flash flash-info">You've muted Books and media, so books are hidden here too. <a href="account?section=muted">Change what you've muted</a></p>
<?php endif; ?>
<?php if (!$books && ($filtered || $view !== 'shelf')): ?>
    <div class="empty">
        <p><?= $filtered ? 'No books match. Try fewer filters, or another search.' : 'The shelf is empty so far.' ?></p>
        <?php if ($member): ?><p><a class="button" href="listing-form?cat=<?= e(urlencode(BOOK_CATEGORY . '/other-books')) ?>"><?= $filtered ? 'Add a book' : 'Add the first book' ?></a></p><?php endif; ?>
    </div>
<?php elseif ($view === 'shelf'): ?>
  <?php
  /*
   * One bookcase, filled like a real one: the books stand in a single run that wraps onto a new
   * plank when a row is full, so it starts as one shelf and grows as books are added. Each group
   * (genre, owner or when added) starts with a brass divider card; a plant, candle or curio stands
   * every few books; and the rest of the last shelf waits for more (with a cat, when there's room).
   */
  $decorRun = array_merge(...BOOKSHELF_DECOR);
  $decorAt = 0;
  $nextDecor = static function () use (&$decorAt, $decorRun): string {
      $kind = $decorRun[$decorAt % count($decorRun)];
      return bookshelf_decor($kind, $decorAt++);
  };
  $addLink = 'listing-form?cat=' . urlencode(BOOK_CATEGORY . '/other-books');
  ?>
  <div class="bookcase">
    <?php // Ivy down the sides and fireflies at the back: decoration only. ?>
    <div class="bookcase-ivy bookcase-ivy-left" aria-hidden="true"><svg focusable="false" viewBox="0 0 30 230" width="30" height="230"><?= bookshelf_vine(225, 1) ?></svg></div>
    <div class="bookcase-ivy bookcase-ivy-right" aria-hidden="true"><svg focusable="false" viewBox="0 0 30 170" width="30" height="170"><?= bookshelf_vine(165, 4) ?></svg></div>
    <div class="bookcase-motes" aria-hidden="true"><?= str_repeat('<span></span>', 10) ?></div>
    <ul class="shelf-row" aria-label="Books">
        <?= $nextDecor() ?>
        <?php $sinceDecor = 0; foreach (bookshelf_shelves($books, $group) as $heading => $groupBooks): $heading = (string) $heading; ?>
            <li class="shelf-divider"><h2><?= e($heading) ?> <span class="shelf-count">(<?= count($groupBooks) ?>)</span></h2></li>
            <?php foreach ($groupBooks as $book): $bid = (int) $book['id']; $status = $statusOf($book); $author = $authorOf($book); $cover = photo_thumb_url($book['photo']); ?>
                <li class="shelf-book">
                    <a class="spine <?= e(book_spine_classes($book)) ?><?= $status === 'sold' || $status === 'on_loan' ? ' is-out' : '' ?>" href="listing?id=<?= $bid ?>" aria-describedby="book-about-<?= $bid ?>">
                        <span class="spine-title"><?= e($book['title']) ?></span>
                        <?php if ($author !== ''): ?><span class="spine-author" aria-hidden="true"><?= e($author) ?></span><?php endif; ?>
                        <span class="spine-badge book-badge-<?= e($status) ?>" aria-hidden="true"><?= e(BOOK_STATUSES[$status][1]) ?></span>
                    </a>
                    <div class="shelf-card">
                        <?php if ($cover): ?><img src="<?= e($cover) ?>" alt="" loading="lazy"><?php else: ?><span class="shelf-card-cover" aria-hidden="true"><?= e(mb_substr((string) $book['title'], 0, 1)) ?></span><?php endif; ?>
                        <strong class="shelf-card-title"><?= e($book['title']) ?></strong>
                        <span class="shelf-card-text" id="book-about-<?= $bid ?>">
                            <?php if ($author !== ''): ?><span>by <?= e($author) ?>.</span><?php endif; ?>
                            <span class="book-badge book-badge-<?= e($status) ?>"><?= e($statusText($book)) ?></span>
                            <?php if ($status !== 'sold' && $status !== 'on_loan' && ($offer = book_offer_text($book)) !== ''): ?><span><?= e($offer) ?></span><?php endif; ?>
                            <span class="meta">From <?= e($book['owner_name']) ?></span>
                        </span>
                        <a class="shelf-card-open" href="listing?id=<?= $bid ?>" tabindex="-1">Open book<span class="sr-only">: <?= e($book['title']) ?></span></a>
                    </div>
                </li>
                <?php if (++$sinceDecor === 9): $sinceDecor = 0; ?><?= $nextDecor() ?><?php endif; ?>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <?php if ($books): ?><?= bookshelf_decor('bookend') ?><?php endif; ?>
        <?php // The rest of the last shelf: things drop out (by container query) as it fills up. ?>
        <li class="shelf-space<?= $books ? '' : ' is-empty' ?>">
            <?= cat_shown_to($viewer, 'booknook') ? bookshelf_cat(bookshelf_cat_skin($viewer), (string) ($viewer['cat_name'] ?? '')) : '' ?>
            <span class="ghost-spines" aria-hidden="true"><span></span><span></span><span></span></span>
            <?php if ($member): ?>
                <a class="shelf-space-sign" href="<?= e($addLink) ?>"><?= $books ? '+ Add a book' : 'Be the first book on the shelf' ?></a>
            <?php elseif (!$books): ?>
                <span class="shelf-space-sign">Waiting for its first book</span>
            <?php endif; ?>
        </li>
    </ul>
  </div>
<?php elseif ($view === 'grid'): ?>
    <ul class="book-grid">
        <?php foreach ($books as $book): $bid = (int) $book['id']; $status = $statusOf($book); $author = $authorOf($book); $cover = photo_thumb_url($book['photo']); ?>
            <li>
                <a class="book-grid-item" href="listing?id=<?= $bid ?>">
                    <span class="book-grid-cover<?= $cover ? '' : ' no-photo' ?>">
                        <?php if ($cover): ?><img src="<?= e($cover) ?>" alt="" loading="lazy"><?php else: ?><span class="<?= e(book_spine_classes($book)) ?>" aria-hidden="true"><?= e(mb_substr((string) $book['title'], 0, 1)) ?></span><?php endif; ?>
                        <span class="book-badge book-badge-<?= e($status) ?>"><?= e($statusText($book)) ?></span>
                    </span>
                    <strong class="book-grid-title"><?= e($book['title']) ?></strong>
                    <?php if ($author !== ''): ?><span class="meta">by <?= e($author) ?></span><?php endif; ?>
                    <?php if ($status !== 'sold' && $status !== 'on_loan' && ($offer = book_offer_text($book)) !== ''): ?><span class="book-grid-offer"><?= e($offer) ?></span><?php endif; ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
<?php else: ?>
    <div class="table-wrap">
        <table class="list-table book-list">
            <thead><tr><th>Title</th><th>Author</th><th>Genre</th><th>Condition</th><th>Status</th><th>Price or loan</th><th>From</th></tr></thead>
            <tbody>
            <?php foreach ($books as $book): $status = $statusOf($book); ?>
                <tr>
                    <td data-label="Title"><a href="listing?id=<?= (int) $book['id'] ?>"><?= e($book['title']) ?></a></td>
                    <td data-label="Author"><?= e($authorOf($book)) ?></td>
                    <td data-label="Genre"><?= e(subcategory_name(BOOK_CATEGORY, (string) $book['subcategory'])) ?></td>
                    <td data-label="Condition"><?= e(CONDITIONS_SHORT[$book['item_condition'] ?? ''] ?? '') ?></td>
                    <td data-label="Status"><span class="book-badge book-badge-<?= e($status) ?>"><?= e($statusText($book)) ?></span></td>
                    <td data-label="Price or loan"><?= $status === 'sold' || $status === 'on_loan' ? '' : e(book_offer_text($book)) ?></td>
                    <td data-label="From"><?= e($book['owner_name']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php if ($more): ?>
    <p class="hint">Showing the first <?= BOOK_SHELF_LIMIT ?> books. Search or filter to find others.</p>
<?php endif; ?>
<?php render_footer();
