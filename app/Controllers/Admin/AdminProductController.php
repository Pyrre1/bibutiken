<?php

class AdminProductController
{
    public static function index(): void
    {
        require_once __DIR__ . '/../../Models/Product.php';
        require_once __DIR__ . '/../../Models/PreOrder.php';
        require_once __DIR__ . '/../../Models/StockSeason.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';

        Auth::requireLogin();

        $message = null;
        $error   = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                $action    = RequestInput::string($_POST, 'action');
                $productId = RequestInput::int($_POST, 'product_id');

                if ($action === 'create') {
                    [$name, $priceOre, $error] = self::readNameAndPrice($_POST);
                    if ($error === null) {
                        Product::createProduct($name, $priceOre, !empty($_POST['needs_manual_work']));
                        $message = 'Produkt skapad.';
                    }

                } elseif ($action === 'update') {
                    [$name, $priceOre, $error] = self::readNameAndPrice($_POST);
                    // Deleted in another tab is a real case, not tampering: say so instead of a 400.
                    if (!Product::exists($productId)) {
                        $error = 'Produkten finns inte längre.';
                    }
                    if ($error === null) {
                        $savedId = Product::updateProduct($productId, $name, $priceOre, !empty($_POST['needs_manual_work']));
                        $message = $savedId === $productId
                            ? 'Produkt uppdaterad.'
                            : 'Produkt uppdaterad. Den har beställningar, så den sparades som ny produkt och lagret som var kvar fördes över.';
                    }

                } elseif ($action === 'toggle_active') {
                    $active = RequestInput::int($_POST, 'active') !== 0;
                    Product::setProductActive($productId, $active);

                } elseif ($action === 'delete') {
                    $result  = Product::deleteOrDeprecateProduct($productId);
                    $message = $result === 'deleted'
                        ? 'Produkten togs bort.'
                        : 'Produkten har tidigare beställningar, lager eller butiksförsäljning och är nu dold.';

                } elseif ($action === 'reorder') {
                    $ids = array_values(RequestInput::intList($_POST, 'ordered_ids'));
                    if (!empty($ids)) Product::updateProductSortOrder($ids);
                    header('Content-Type: application/json');
                    echo json_encode(['ok' => true]);
                    exit;

                } elseif ($action === 'lagersaldo_create') {
                    $pid      = self::knownProductId(RequestInput::int($_POST, 'saldo_product_id'));
                    $qty      = RequestInput::wholeNumber($_POST, 'saldo_quantity');
                    $date     = RequestInput::date($_POST, 'saldo_date');
                    $priceOre = RequestInput::priceOre($_POST, 'saldo_price_kr');
                    if ($pid <= 0 || !self::isValidQuantity($qty) || $date === null || $priceOre === null || $priceOre <= 0) {
                        $error = 'Fyll i alla fält för lagerpåfyllning.';
                    } else {
                        PreOrder::addLagersaldo($pid, $qty, $date, $priceOre);
                        $message = 'Lagerpåfyllning sparad och priser omräknade.';
                    }

                } elseif ($action === 'lagersaldo_delete') {
                    $sid = RequestInput::int($_POST, 'saldo_id');
                    if ($sid > 0) {
                        PreOrder::deleteLagersaldo($sid);
                        $message = 'Lagerrad borttagen och priser omräknade.';
                    }

                } elseif ($action === 'season_close') {
                    $closed  = StockSeason::close();
                    $message = sprintf(
                        'Säsongen är stängd. %d lagerrader med det som var kvar fördes över, %d gamla lagerrader och %d butiksförsäljningar togs bort.',
                        $closed['carried'],
                        $closed['batches'],
                        $closed['sales']
                    );

                } elseif ($action === 'local_sale_delete') {
                    $lsid = RequestInput::int($_POST, 'ls_id');
                    if ($lsid > 0) {
                        PreOrder::deleteLocalSale($lsid);
                        $message = 'Butiksförsäljning borttagen och priser omräknade.';
                    }

                } elseif ($action === 'local_sales_create') {
                    $productIds = array_map(self::knownProductId(...), RequestInput::intList($_POST, 'ls_product_id'));
                    $quantities = RequestInput::stringList($_POST, 'ls_quantity');
                    $dates      = RequestInput::stringList($_POST, 'ls_date');
                    $rows       = [];
                    $valid      = true;
                    // Rows pair the three lists by index, as the form posts them.
                    foreach ($productIds as $i => $pid) {
                        $qty  = RequestInput::wholeNumber($quantities, (string) $i);
                        $date = RequestInput::date($dates, (string) $i);
                        if ($pid <= 0 || !self::isValidQuantity($qty) || $date === null) { $valid = false; break; }
                        $rows[] = ['product_id' => $pid, 'quantity' => $qty, 'sold_at' => $date];
                    }
                    if (!$valid || empty($rows)) {
                        $error = 'Fyll i alla fält för butiksförsäljning.';
                    } else {
                        PreOrder::addLocalSales($rows);
                        $message = 'Butiksförsäljning sparad och priser omräknade.';
                    }
                }
            }
        }

        $products     = Product::getAllProductsAdmin();
        $lagersaldo   = PreOrder::getLagersaldo();
        $localSales   = PreOrder::getLocalSales();
        $seasonSummary  = StockSeason::summary();
        $seasonClosedAt = StockSeason::closedAt();
        $pageTitle    = 'Produkter';
        $activePage   = 'products';
        $extraScripts = ['/assets/js/admin-products.js'];
        $extraStyles  = ['/assets/css/admin-products.css'];

        require __DIR__ . '/../../Views/admin/_header.php';
        require __DIR__ . '/../../Views/admin/produkter.php';
        require __DIR__ . '/../../Views/admin/_footer.php';
    }

    /**
     * @param array<string, mixed> $post
     * @return array{string, int, ?string} name, price in öre, form error (null = valid)
     */
    private static function readNameAndPrice(array $post): array
    {
        $name     = trim(RequestInput::string($post, 'name'));
        $priceOre = RequestInput::priceOre($post, 'price_kr');

        if ($name === '' || $priceOre === null || $priceOre <= 0) {
            return [$name, 0, 'Ange namn och ett giltigt pris.'];
        }
        if (mb_strlen($name) > Product::NAME_MAX_LENGTH) {
            return [$name, $priceOre, 'Namn får vara högst ' . Product::NAME_MAX_LENGTH . ' tecken.'];
        }
        return [$name, $priceOre, null];
    }

    /** 0 = nothing chosen (a form error). Any other id comes from a product select, so unknown = tampered. */
    private static function knownProductId(int $productId): int
    {
        if ($productId !== 0 && !Product::exists($productId)) {
            throw new BadRequestException("Unknown product id {$productId}");
        }
        return $productId;
    }

    private static function isValidQuantity(?int $quantity): bool
    {
        return $quantity !== null && $quantity >= 1 && $quantity <= Product::QUANTITY_MAX;
    }
}