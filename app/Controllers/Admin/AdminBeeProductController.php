<?php

class AdminBeeProductController
{
    public static function index(): void
    {
        require_once __DIR__ . '/../../Models/BeeProduct.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';

        Auth::requireLogin();

        $message = null;
        $error   = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
            } else {
                $action = RequestInput::string($_POST, 'action');
                $id     = RequestInput::int($_POST, 'product_id');

                if ($action === 'create') {
                    [$fields, $error] = self::readProductFields($_POST);
                    if ($error === null) {
                        BeeProduct::create(...$fields);
                        $message = 'Produkt skapad.';
                    }

                } elseif ($action === 'update') {
                    [$fields, $error] = self::readProductFields($_POST);
                    if ($error === null && $id <= 0) {
                        $error = 'Fyll i alla fält.';
                    }
                    if ($error === null) {
                        BeeProduct::update($id, ...$fields);
                        $message = 'Produkt uppdaterad.';
                    }

                } elseif ($action === 'toggle_active') {
                    $active = RequestInput::int($_POST, 'active') !== 0;
                    BeeProduct::setActive($id, $active);

                } elseif ($action === 'delete') {
                    BeeProduct::delete($id);
                    $message = 'Produkt borttagen.';

                } elseif ($action === 'reorder') {
                    $ids = array_values(RequestInput::intList($_POST, 'ordered_ids'));
                    if (!empty($ids)) {
                        BeeProduct::updateSortOrder($ids);
                    }
                    header('Content-Type: application/json');
                    echo json_encode(['ok' => true]);
                    exit;
                }
            }
        }

        $products     = BeeProduct::getAllAdmin();
        $types        = BeeProduct::getAllTypes();
        $pageTitle    = 'Egna produkter';
        $activePage   = 'local';
        $extraStyles  = ['/assets/css/admin-local-products.css'];
        $extraScripts = ['/assets/js/admin-local-products.js'];

        require __DIR__ . '/../../Views/admin/_header.php';
        require __DIR__ . '/../../Views/admin/biprodukter.php';
        require __DIR__ . '/../../Views/admin/_footer.php';
    }

    /**
     * Fields shared by create and update, in BeeProduct::create argument order.
     * @param array<string, mixed> $post
     * @return array{array{int, string, string, ?string, int}, ?string} fields, form error (null = valid)
     */
    private static function readProductFields(array $post): array
    {
        $typeId      = self::knownTypeId(RequestInput::int($post, 'type_id'));
        $size        = trim(RequestInput::string($post, 'size'));
        $name        = trim(RequestInput::string($post, 'name'));
        $description = trim(RequestInput::string($post, 'description'));
        $priceOre    = RequestInput::priceOre($post, 'price_kr');
        $fields      = [$typeId, $size, $name, $description ?: null, $priceOre ?? 0];

        if ($typeId <= 0 || $size === '' || $name === '' || $priceOre === null || $priceOre <= 0) {
            return [$fields, 'Fyll i typ, storlek, namn och ett giltigt pris.'];
        }
        if (mb_strlen($size) > BeeProduct::SIZE_MAX_LENGTH) {
            return [$fields, 'Storlek får vara högst ' . BeeProduct::SIZE_MAX_LENGTH . ' tecken.'];
        }
        if (mb_strlen($name) > BeeProduct::NAME_MAX_LENGTH) {
            return [$fields, 'Namn får vara högst ' . BeeProduct::NAME_MAX_LENGTH . ' tecken.'];
        }
        if (mb_strlen($description) > BeeProduct::DESCRIPTION_MAX_LENGTH) {
            return [$fields, 'Beskrivning får vara högst ' . BeeProduct::DESCRIPTION_MAX_LENGTH . ' tecken.'];
        }
        return [$fields, null];
    }

    /** 0 = nothing chosen (a form error). Any other id comes from the type select, so unknown = tampered. */
    private static function knownTypeId(int $typeId): int
    {
        $knownIds = array_map('intval', array_column(BeeProduct::getAllTypes(), 'id'));
        if ($typeId !== 0 && !in_array($typeId, $knownIds, true)) {
            throw new BadRequestException("Unknown type_id {$typeId}");
        }
        return $typeId;
    }
}