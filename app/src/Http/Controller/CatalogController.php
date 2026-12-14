<?php

declare(strict_types=1);

namespace App\Http\Controller;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Catalog\ProductRepository;
use App\Domain\CustomField\CustomFieldRepository;
use App\Domain\Order\StatusRepository;

/** Каталог, склади та довідники. */
final class CatalogController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly StatusRepository $statuses,
        private readonly CustomFieldRepository $customFields,
        private readonly Database $db,
    ) {
    }

    public function products(Request $request): Response
    {
        return Response::data($this->products->listWithStock());
    }

    /** PUT /products/{id} {"price": 12999, "is_active": true} */
    public function updateProduct(Request $request): Response
    {
        $data = array_intersect_key($request->json(), array_flip(['price', 'is_active', 'name']));
        if (isset($data['price']) && (!is_numeric($data['price']) || $data['price'] <= 0)) {
            throw new HttpException(422, 'Ціна має бути додатним числом', 'validation_failed');
        }
        if ($data !== []) {
            $this->products->update($request->intParam('id'), $data);
        }

        return Response::data(['updated' => array_keys($data)]);
    }

    /** Довідники одним запитом: статуси, склади, кастомні поля. */
    public function dictionaries(Request $request): Response
    {
        return Response::data([
            'statuses' => array_values($this->statuses->all()),
            'warehouses' => $this->db->fetchAll('SELECT * FROM warehouses ORDER BY id'),
            'custom_fields' => $this->customFields->definitions(),
        ]);
    }
}
