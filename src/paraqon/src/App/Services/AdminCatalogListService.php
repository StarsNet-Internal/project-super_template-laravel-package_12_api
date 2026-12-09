<?php

namespace StarsNet\Project\Paraqon\App\Services;

use App\Enums\LoginType;
use App\Enums\Status;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Facades\Schema;
use MongoDB\BSON\ObjectId;
use Starsnet\Project\Paraqon\App\Models\AuctionLot;
use Starsnet\Project\Paraqon\App\Models\Bid;
use StarsNet\Project\Paraqon\App\Models\LocationHistory;

class AdminCatalogListService
{
    private static bool $indexesReady = false;

    public function listProducts(Request $request): LengthAwarePaginator
    {
        $this->ensureIndexes();
        [$perPage, $page] = $this->pageInputs($request, 50);
        [$sortBy, $sortOrder] = $this->sortInputs($request, ['stock_no', 'created_at'], 'stock_no');

        $ids = $this->stringList($request->input('ids'));
        if ($ids !== []) {
            return $this->productsByIds($ids, $perPage, $page, $sortBy, $sortOrder);
        }

        $query = Product::query()->where('status', '!=', Status::DELETED->value);

        if (!$request->boolean('include_ended')) {
            $currentIds = $this->productIdsOnCurrentStores();
            $assignedIds = $this->assignedProductIds();
            $query->where(function ($inner) use ($currentIds, $assignedIds) {
                $inner->whereIn('_id', $currentIds !== [] ? $currentIds : ['__none__']);
                if ($assignedIds !== []) {
                    $inner->orWhereNotIn('_id', $assignedIds);
                } else {
                    $inner->orWhereNotNull('_id');
                }
            });
        }

        $this->applyKeyword($query, $request, function ($inner, string $pattern, string $keyword) {
            $inner->where('stock_no', 'regexp', $pattern)
                ->orWhere('title.en', 'regexp', $pattern)
                ->orWhereRaw([
                    '$expr' => [
                        '$regexMatch' => [
                            'input' => [
                                '$concat' => [
                                    ['$ifNull' => ['$prefix', '']],
                                    ['$ifNull' => ['$stock_no', '']],
                                ],
                            ],
                            'regex' => preg_quote($keyword, '/'),
                            'options' => 'i',
                        ],
                    ],
                ]);
        });

        $query->orderBy($sortBy, $sortOrder);
        $paginator = $this->paginate($query, $perPage, $page);
        $products = $paginator->getCollection();
        $productIds = $products->map(fn ($product) => (string) $product->_id)->all();

        $variantsByProduct = $this->variantSummaries($productIds);
        $latestLots = $this->latestLots($productIds);
        $locations = $this->latestLocations($productIds);

        $customerIds = [];
        foreach ($products as $product) {
            $lot = $latestLots[(string) $product->_id] ?? null;
            $sellerId = $lot['owned_by_customer_id'] ?? $product->owned_by_customer_id;
            $buyerId = $lot['winning_bid_customer_id'] ?? null;
            if ($sellerId) $customerIds[] = (string) $sellerId;
            if ($buyerId) $customerIds[] = (string) $buyerId;
        }
        $usernames = $this->usernamesByCustomerId($customerIds);

        $rows = $products->map(function ($product) use ($variantsByProduct, $latestLots, $locations, $usernames) {
            $id = (string) $product->_id;
            $lot = $latestLots[$id] ?? null;
            $sellerId = (string) ($lot['owned_by_customer_id'] ?? $product->owned_by_customer_id ?? '');
            $buyerId = (string) ($lot['winning_bid_customer_id'] ?? '');
            $summary = $variantsByProduct[$id] ?? ['prices' => [], 'first_variant_id' => null];
            $prices = $summary['prices'];
            $minPrice = $prices === [] ? 0 : max(min($prices), 0);

            $titles = is_array($product->title) ? $product->title : ['en' => (string) $product->title];
            return [
                '_id' => $id,
                'prefix' => $product->prefix,
                'stock_no' => $product->stock_no,
                'image' => $this->firstImage($product->images),
                'title' => $titles['en'] ?? '',
                'titles' => $titles,
                'status' => $product->status,
                'owned_by_customer_id' => $product->owned_by_customer_id ? (string) $product->owned_by_customer_id : null,
                'min_original_price' => $minPrice,
                'first_variant_id' => $summary['first_variant_id'],
                'seller_username' => $sellerId !== '' ? ($usernames[$sellerId] ?? null) : null,
                'buyer_username' => $buyerId !== '' ? ($usernames[$buyerId] ?? null) : null,
                'location' => $locations[$id] ?? null,
            ];
        })->values();

        return $paginator->setCollection($rows);
    }

    public function listAuctionLots(Request $request): LengthAwarePaginator
    {
        $this->ensureIndexes();
        [$perPage, $page] = $this->pageInputs($request, 50);
        $storeId = $request->input('store_id');
        $productId = $request->input('product_id');
        $sortDefaults = $storeId ? 'lot_number' : 'created_at';
        [$sortBy, $sortOrder] = $this->sortInputs(
            $request,
            ['lot_number', 'starting_price', 'current_bid', 'created_at'],
            $sortDefaults
        );
        if (!$request->filled('sort_by') && $storeId) {
            $sortOrder = 'asc';
        }

        $restrictStores = !$productId || $storeId;
        $storeIds = $restrictStores
            ? $this->lotStoreIds(
                is_string($storeId) ? $storeId : null,
                $request->boolean('include_ended'),
                $request->boolean('include_daily')
            )
            : [];

        $query = AuctionLot::query()
            ->where('status', '!=', Status::DELETED->value)
            ->whereNotNull('lot_number');
        if ($productId) {
            $query->whereIn('product_id', $this->idMatchList([(string) $productId]));
        }
        if ($restrictStores) {
            $query->whereIn('store_id', $storeIds !== [] ? $storeIds : ['__none__']);
        }

        $this->applyKeyword($query, $request, function ($inner, string $pattern, string $keyword) {
            $inner->where('title.en', 'regexp', $pattern);
            if (is_numeric($keyword)) {
                $inner->orWhere('lot_number', (int) $keyword)
                    ->orWhere('lot_number', (string) $keyword);
            }
        });

        $query->orderBy($sortBy, $sortOrder);
        $paginator = $this->paginate($query, $perPage, $page);
        $lots = $paginator->getCollection();

        $productIds = $lots->pluck('product_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all();
        $images = $this->imagesByProductId($productIds);
        $stats = $this->bidStats($lots->map(fn ($lot) => (string) $lot->_id)->all());
        $stores = $this->storesById(
            $lots->pluck('store_id')->filter()->map(fn ($id) => (string) $id)->unique()->values()->all()
        );

        $rows = $lots->map(function ($lot) use ($stores, $images, $stats) {
            $id = (string) $lot->_id;
            $stat = $stats[$id] ?? ['bid_count' => 0, 'participated_user_count' => 0, 'last_bid_placed_at' => null];
            $title = $lot->title;
            $titles = is_array($title) ? $title : ['en' => (string) $title];

            return [
                '_id' => $id,
                'product_id' => $lot->product_id ? (string) $lot->product_id : null,
                'store_id' => (string) $lot->store_id,
                'store_title' => $stores[(string) $lot->store_id] ?? '',
                'lot_number' => $lot->lot_number,
                'status' => $lot->status,
                'image' => $images[(string) $lot->product_id] ?? null,
                'title' => $titles['en'] ?? '',
                'titles' => $titles,
                'starting_price' => $lot->starting_price,
                'reserve_price' => $lot->reserve_price,
                'current_bid' => $lot->current_bid,
                'commission_rate' => $lot->commission_rate,
                'is_bid_placed' => (bool) $lot->is_bid_placed,
                'is_disabled' => (bool) $lot->is_disabled,
                'winning_bid_customer_id' => $lot->winning_bid_customer_id ? (string) $lot->winning_bid_customer_id : null,
                'owned_by_customer_id' => $lot->owned_by_customer_id ? (string) $lot->owned_by_customer_id : null,
                'start_datetime' => $lot->start_datetime,
                'end_datetime' => $lot->end_datetime,
                'bid_count' => $stat['bid_count'],
                'participated_user_count' => $stat['participated_user_count'],
                'last_bid_placed_at' => $stat['last_bid_placed_at'],
                'created_at' => $lot->created_at,
            ];
        })->values();

        return $paginator->setCollection($rows);
    }

    public function listCustomers(Request $request): LengthAwarePaginator
    {
        $this->ensureIndexes();
        [$perPage, $page] = $this->pageInputs($request, 50);
        [$sortBy, $sortOrder] = $this->sortInputs($request, ['created_at'], 'created_at');

        $query = $this->eligibleAccountsQuery($request);
        $this->applyKeyword($query, $request, function ($inner, string $pattern) {
            $inner->where('username', 'regexp', $pattern)
                ->orWhere('last_name', 'regexp', $pattern)
                ->orWhere('email', 'regexp', $pattern)
                ->orWhere('phone', 'regexp', $pattern);
        });
        $query->orderBy($sortBy, $sortOrder);
        $paginator = $this->paginate($query, $perPage, $page);
        $accounts = $paginator->getCollection();
        $customers = Customer::query()
            ->whereIn('account_id', $this->idMatchList($accounts->map(fn ($account) => (string) $account->_id)->all()))
            ->get()
            ->keyBy(fn ($customer) => (string) $customer->account_id);

        $rows = $accounts->map(function ($account) use ($customers) {
            $customer = $customers[(string) $account->_id] ?? null;
            if (is_null($customer)) return null;
            return $this->customerRow($customer, $account);
        })->filter()->values();

        return $paginator->setCollection($rows);
    }

    public function searchCustomers(Request $request): LengthAwarePaginator
    {
        $this->ensureIndexes();
        [$perPage, $page] = $this->pageInputs($request, 20);
        $id = $request->input('id');
        $keyword = trim((string) $request->input('q', ''));
        $accountId = trim((string) $request->input('account_id', ''));
        $ids = $this->stringList($request->input('ids'));

        if (is_string($id) && $id !== '' && $keyword === '') {
            $customer = Customer::find($id);
            $account = $customer ? Account::find($customer->account_id) : null;
            $row = $customer ? [$this->searchRow($customer, $account)] : [];
            return $this->manualPage($row, count($row), $perPage, 1);
        }

        if ($accountId !== '' && $keyword === '' && $ids === []) {
            $customer = Customer::query()
                ->whereIn('account_id', $this->idMatchList([$accountId]))
                ->first();
            $account = $customer ? Account::find($customer->account_id) : null;
            $row = $customer ? [$this->searchRow($customer, $account)] : [];
            return $this->manualPage($row, count($row), $perPage, 1);
        }

        if ($ids !== [] && $keyword === '') {
            return $this->customersByIds($ids, $perPage, $page);
        }

        if (mb_strlen($keyword) < 2) {
            return $this->manualPage([], 0, $perPage, $page);
        }

        $query = $this->eligibleAccountsQuery($request);
        $this->applyKeyword($query, $request, function ($inner, string $pattern) {
            $inner->where('username', 'regexp', $pattern)
                ->orWhere('last_name', 'regexp', $pattern)
                ->orWhere('email', 'regexp', $pattern)
                ->orWhere('phone', 'regexp', $pattern);
        }, 'q');

        $query->orderBy('username');
        $paginator = $this->paginate($query, $perPage, $page);
        $accounts = $paginator->getCollection();
        $customers = Customer::query()
            ->whereIn('account_id', $this->idMatchList($accounts->map(fn ($account) => (string) $account->_id)->all()))
            ->get()
            ->keyBy(fn ($customer) => (string) $customer->account_id);

        $rows = $accounts->map(function ($account) use ($customers) {
            $customer = $customers[(string) $account->_id] ?? null;
            if (is_null($customer)) return null;
            return $this->searchRow($customer, $account);
        })->filter()->values();

        return $paginator->setCollection($rows);
    }

    public function ensureIndexes(): void
    {
        if (self::$indexesReady) return;
        self::$indexesReady = true;

        try {
            Product::raw(function ($collection) {
                $collection->createIndex(['status' => 1, 'stock_no' => -1], ['name' => 'admin_list_status_stock_no']);
                $collection->createIndex(['owned_by_customer_id' => 1], ['name' => 'admin_list_owned_by_customer']);
                return $collection;
            });
            AuctionLot::raw(function ($collection) {
                $collection->createIndex(['store_id' => 1, 'status' => 1, 'lot_number' => 1], ['name' => 'admin_list_store_status_lot']);
                $collection->createIndex(['product_id' => 1, 'status' => 1], ['name' => 'admin_list_product_status']);
                $collection->createIndex(['winning_bid_customer_id' => 1], ['name' => 'admin_list_winning_customer']);
                return $collection;
            });
            Bid::raw(function ($collection) {
                $collection->createIndex(['auction_lot_id' => 1, 'created_at' => 1], ['name' => 'admin_list_lot_created']);
                return $collection;
            });
            Account::raw(function ($collection) {
                $collection->createIndex(['username' => 1], ['name' => 'admin_list_username']);
                $collection->createIndex(['email' => 1], ['name' => 'admin_list_email']);
                $collection->createIndex(['phone' => 1], ['name' => 'admin_list_phone']);
                return $collection;
            });
            if (
                Schema::hasColumn('users', 'is_staff')
                && Schema::hasColumn('users', 'is_deleted')
                && Schema::hasColumn('users', 'type')
            ) {
                Schema::table('users', function ($table) {
                    $table->index(['is_staff', 'is_deleted', 'type'], 'users_staff_deleted_type_index');
                });
            }
        } catch (\Throwable $exception) {
            // Indexes are optional. A duplicate index or a missing users column must not fail the list.
        }
    }

    private function productIdsOnCurrentStores(): array
    {
        $storeIds = Store::query()
            ->get(['_id', 'end_datetime'])
            ->filter(fn ($store) => !$this->isStoreEnded($store))
            ->map(fn ($store) => (string) $store->_id)
            ->values()
            ->all();

        if ($storeIds === []) return [];

        return AuctionLot::query()
            ->where('status', '!=', Status::DELETED->value)
            ->whereIn('store_id', $storeIds)
            ->pluck('product_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function assignedProductIds(): array
    {
        return AuctionLot::query()
            ->where('status', '!=', Status::DELETED->value)
            ->whereNotNull('product_id')
            ->pluck('product_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function variantPrices(array $productIds): array
    {
        if ($productIds === []) return [];

        $grouped = [];
        ProductVariant::query()
            ->whereIn('product_id', $this->idMatchList($productIds))
            ->whereIn('status', [Status::DRAFT->value, Status::ACTIVE->value, Status::ARCHIVED->value])
            ->get(['product_id', 'price'])
            ->each(function ($variant) use (&$grouped) {
                $grouped[(string) $variant->product_id][] = (float) $variant->price;
            });

        return $grouped;
    }

    private function latestLots(array $productIds): array
    {
        if ($productIds === []) return [];

        $latest = [];
        AuctionLot::query()
            ->whereIn('product_id', $this->idMatchList($productIds))
            ->where('status', '!=', Status::DELETED->value)
            ->orderBy('created_at', 'desc')
            ->get(['product_id', 'owned_by_customer_id', 'winning_bid_customer_id', 'created_at'])
            ->each(function ($lot) use (&$latest) {
                $productId = (string) $lot->product_id;
                if (!isset($latest[$productId])) {
                    $latest[$productId] = [
                        'owned_by_customer_id' => $lot->owned_by_customer_id ? (string) $lot->owned_by_customer_id : null,
                        'winning_bid_customer_id' => $lot->winning_bid_customer_id ? (string) $lot->winning_bid_customer_id : null,
                    ];
                }
            });

        return $latest;
    }

    private function latestLocations(array $productIds): array
    {
        if ($productIds === []) return [];

        $locations = [];
        LocationHistory::query()
            ->whereIn('product_id', $this->idMatchList($productIds))
            ->orderBy('created_at', 'desc')
            ->get(['product_id', 'location', 'created_at'])
            ->each(function ($history) use (&$locations) {
                $productId = (string) $history->product_id;
                if (isset($locations[$productId])) return;
                $location = $history->location;
                $locations[$productId] = is_array($location) ? ($location['location'] ?? null) : null;
            });

        return $locations;
    }

    private function usernamesByCustomerId(array $customerIds): array
    {
        $customerIds = array_values(array_unique(array_filter($customerIds)));
        if ($customerIds === []) return [];

        $customers = Customer::query()->whereIn('_id', $customerIds)->get(['_id', 'account_id']);
        $accounts = $this->accountsById($customers->pluck('account_id')->all());
        $names = [];
        foreach ($customers as $customer) {
            $account = $accounts[(string) $customer->account_id] ?? null;
            $names[(string) $customer->_id] = $account->username ?? null;
        }
        return $names;
    }

    private function lotStoreIds(?string $storeId, bool $includeEnded, bool $includeDaily = false): array
    {
        return Store::query()
            ->get(['_id', 'end_datetime', 'title', 'status'])
            ->filter(function ($store) use ($storeId, $includeEnded, $includeDaily) {
                if ($store->status === Status::DELETED->value) return false;
                if ($storeId) return (string) $store->_id === $storeId;
                $title = is_array($store->title) ? ($store->title['en'] ?? '') : '';
                if (!$includeDaily && stripos($title, 'Daily Auction') !== false) return false;
                if ($includeEnded) return true;
                return !$this->isStoreEnded($store);
            })
            ->map(fn ($store) => (string) $store->_id)
            ->values()
            ->all();
    }

    private function storesById(array $storeIds): array
    {
        if ($storeIds === []) return [];
        $titles = [];
        Store::query()->whereIn('_id', $storeIds)->get(['_id', 'title'])->each(function ($store) use (&$titles) {
            $title = $store->title;
            $titles[(string) $store->_id] = is_array($title) ? ($title['en'] ?? '') : (string) $title;
        });
        return $titles;
    }

    private function imagesByProductId(array $productIds): array
    {
        if ($productIds === []) return [];
        $images = [];
        Product::query()->whereIn('_id', $productIds)->get(['_id', 'images'])->each(function ($product) use (&$images) {
            $images[(string) $product->_id] = $this->firstImage($product->images);
        });
        return $images;
    }

    private function bidStats(array $lotIds): array
    {
        if ($lotIds === []) return [];

        $matchIds = [];
        foreach ($lotIds as $lotId) {
            $matchIds[] = (string) $lotId;
            try {
                $matchIds[] = new ObjectId((string) $lotId);
            } catch (\Throwable $exception) {
            }
        }

        $cursor = Bid::raw(function ($collection) use ($matchIds) {
            return $collection->aggregate([
                ['$match' => ['auction_lot_id' => ['$in' => $matchIds]]],
                ['$group' => [
                    '_id' => '$auction_lot_id',
                    'bid_count' => ['$sum' => 1],
                    'customers' => ['$addToSet' => '$customer_id'],
                    'last_bid_placed_at' => ['$max' => '$created_at'],
                ]],
            ]);
        });

        $stats = [];
        foreach ($cursor as $row) {
            if (is_object($row) && method_exists($row, 'getArrayCopy')) {
                $row = $row->getArrayCopy();
            }
            $customers = $row['customers'] ?? [];
            $stats[(string) $row['_id']] = [
                'bid_count' => (int) ($row['bid_count'] ?? 0),
                'participated_user_count' => is_countable($customers) ? count($customers) : 0,
                'last_bid_placed_at' => $this->dateString($row['last_bid_placed_at'] ?? null),
            ];
        }
        return $stats;
    }

    private function eligibleAccountsQuery(Request $request): Builder
    {
        $excludedUserIds = User::query()
            ->where(function ($query) {
                $query->where('is_deleted', true)
                    ->orWhere('is_staff', true)
                    ->orWhere('type', LoginType::TEMP->value);
            })
            ->pluck('id')
            ->all();

        $query = Account::query()->whereNotNull('user_id');
        if ($excludedUserIds !== []) {
            $query->whereNotIn('user_id', $excludedUserIds);
        }
        $this->applyAccountVisibility($query, (string) $request->input('vendor_domain', ''));
        return $query;
    }

    private function idMatchList(array $ids): array
    {
        $match = [];
        foreach ($ids as $id) {
            if ($id === null || $id === '') continue;
            $match[] = (string) $id;
            try {
                $match[] = new ObjectId((string) $id);
            } catch (\Throwable $exception) {
            }
        }
        return $match === [] ? ['__none__'] : $match;
    }

    private function applyAccountVisibility(Builder $query, string $vendorDomain): void
    {
        $query->where(function ($outer) use ($vendorDomain) {
            $outer->where(function ($email) use ($vendorDomain) {
                $email->whereNotNull('email')
                    ->where('email', '!=', '')
                    ->where('email', 'not regexp', '/starsnet/i');
                if ($vendorDomain !== '') {
                    $email->where('email', 'not regexp', '/' . preg_quote($vendorDomain, '/') . '/i');
                }
            })->orWhere(function ($phone) {
                $phone->whereNotNull('phone')
                    ->where('phone', '!=', '')
                    ->where('area_code', '!=', '0');
            });
        });
    }

    private function productsByIds(array $ids, int $perPage, int $page, string $sortBy, string $sortOrder): LengthAwarePaginator
    {
        $query = Product::query()
            ->where('status', '!=', Status::DELETED->value)
            ->whereIn('_id', $this->idMatchList($ids))
            ->orderBy($sortBy, $sortOrder);
        $paginator = $this->paginate($query, $perPage, $page);
        $products = $paginator->getCollection();
        $productIds = $products->map(fn ($product) => (string) $product->_id)->all();
        $variants = $this->variantSummaries($productIds);

        $rows = $products->map(function ($product) use ($variants) {
            $id = (string) $product->_id;
            $summary = $variants[$id] ?? ['prices' => [], 'first_variant_id' => null];
            $prices = $summary['prices'];
            $titles = is_array($product->title) ? $product->title : ['en' => (string) $product->title];
            $images = is_array($product->images) ? array_values(array_filter($product->images, 'is_string')) : [];

            return [
                '_id' => $id,
                'prefix' => $product->prefix,
                'stock_no' => $product->stock_no,
                'image' => $images[0] ?? null,
                'images' => $images,
                'title' => $titles['en'] ?? '',
                'titles' => $titles,
                'status' => $product->status,
                'owned_by_customer_id' => $product->owned_by_customer_id ? (string) $product->owned_by_customer_id : null,
                'min_original_price' => $prices === [] ? 0 : max(min($prices), 0),
                'first_variant_id' => $summary['first_variant_id'],
            ];
        })->values();

        return $paginator->setCollection($rows);
    }

    private function variantSummaries(array $productIds): array
    {
        if ($productIds === []) return [];

        $grouped = [];
        ProductVariant::query()
            ->whereIn('product_id', $this->idMatchList($productIds))
            ->whereIn('status', [Status::DRAFT->value, Status::ACTIVE->value, Status::ARCHIVED->value])
            ->get(['_id', 'product_id', 'price'])
            ->each(function ($variant) use (&$grouped) {
                $id = (string) $variant->product_id;
                if (!isset($grouped[$id])) {
                    $grouped[$id] = ['prices' => [], 'first_variant_id' => (string) $variant->_id];
                }
                $grouped[$id]['prices'][] = (float) $variant->price;
            });
        return $grouped;
    }

    private function customersByIds(array $ids, int $perPage, int $page): LengthAwarePaginator
    {
        $customers = Customer::query()
            ->whereIn('_id', $this->idMatchList($ids))
            ->get();
        $accounts = $this->accountsById($customers->pluck('account_id')->all());
        $rows = $customers->map(function ($customer) use ($accounts) {
            return $this->searchRow($customer, $accounts[(string) $customer->account_id] ?? null);
        })->filter()->values();
        $slice = $rows->slice(($page - 1) * $perPage, $perPage)->values()->all();
        return $this->manualPage($slice, $rows->count(), $perPage, $page);
    }

    private function stringList($value): array
    {
        if (is_string($value)) $value = explode(',', $value);
        if (!is_array($value)) return [];

        $ids = [];
        foreach ($value as $item) {
            if (!is_string($item) && !is_numeric($item)) continue;
            $item = trim((string) $item);
            if ($item !== '') $ids[] = $item;
        }
        return array_slice(array_values(array_unique($ids)), 0, 100);
    }

    private function accountsById(array $accountIds): array
    {
        $accountIds = array_values(array_filter(array_map('strval', $accountIds)));
        if ($accountIds === []) return [];

        $accounts = [];
        Account::query()
            ->whereIn('_id', $accountIds)
            ->get(['_id', 'username', 'first_name', 'last_name', 'email', 'area_code', 'phone', 'source', 'client_no', 'legal_name_verification'])
            ->each(function ($account) use (&$accounts) {
                $accounts[(string) $account->_id] = $account;
            });
        return $accounts;
    }

    private function customerRow($customer, $account): array
    {
        $source = null;
        if ($account && is_array($account->source)) {
            $source = $account->source['text']['en'] ?? null;
        }

        return [
            '_id' => (string) $customer->_id,
            'account_id' => $customer->account_id ? (string) $customer->account_id : null,
            'created_at' => $customer->created_at,
            'username' => $account->username ?? null,
            'first_name' => $account->first_name ?? null,
            'last_name' => $account->last_name ?? null,
            'email' => $account->email ?? null,
            'area_code' => $account->area_code ?? null,
            'phone' => $account->phone ?? null,
            'client_no' => $account->client_no ?? null,
            'legal_name' => is_array($account->legal_name_verification ?? null)
                ? ($account->legal_name_verification['name'] ?? null)
                : null,
            'source' => $source,
            'source_value' => is_array($account->source ?? null) ? ($account->source['value'] ?? null) : null,
        ];
    }

    private function searchRow($customer, $account): array
    {
        $source = null;
        $sourceValue = null;
        if ($account && is_array($account->source)) {
            $source = $account->source['text']['en'] ?? null;
            $sourceValue = $account->source['value'] ?? null;
        }

        return [
            '_id' => (string) $customer->_id,
            'account_id' => $customer->account_id ? (string) $customer->account_id : null,
            'created_at' => $customer->created_at,
            'username' => $account?->username,
            'first_name' => $account?->first_name,
            'last_name' => $account?->last_name,
            'email' => $account?->email,
            'area_code' => $account?->area_code,
            'phone' => $account?->phone,
            'client_no' => $account?->client_no,
            'legal_name' => $account && is_array($account->legal_name_verification ?? null)
                ? ($account->legal_name_verification['name'] ?? null)
                : null,
            'source' => $source,
            'source_value' => $sourceValue,
        ];
    }

    private function applyKeyword(Builder $query, Request $request, callable $apply, string $input = 'keyword'): void
    {
        $keyword = trim((string) $request->input($input, ''));
        if ($keyword === '') return;
        $pattern = '/' . preg_quote($keyword, '/') . '/i';
        $query->where(function ($inner) use ($apply, $pattern, $keyword) {
            $apply($inner, $pattern, $keyword);
        });
    }

    private function pageInputs(Request $request, int $defaultPerPage): array
    {
        $perPage = (int) $request->input('per_page', $defaultPerPage);
        $perPage = max(1, min($perPage, 100));
        $page = max(1, (int) $request->input('page', 1));
        return [$perPage, $page];
    }

    private function sortInputs(Request $request, array $allowed, string $default): array
    {
        $sortBy = (string) $request->input('sort_by', $default);
        if (!in_array($sortBy, $allowed, true)) $sortBy = $default;
        $sortOrder = strtolower((string) $request->input('sort_order', 'desc')) === 'asc' ? 'asc' : 'desc';
        return [$sortBy, $sortOrder];
    }

    private function paginate(Builder $query, int $perPage, int $page): Paginator
    {
        $total = (clone $query)->count();
        $items = $query->skip(($page - 1) * $perPage)->take($perPage)->get();
        return $this->manualPage($items, $total, $perPage, $page);
    }

    private function manualPage($items, int $total, int $perPage, int $page): Paginator
    {
        return new Paginator($items, $total, max($perPage, 1), $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]);
    }

    private function firstImage($images): ?string
    {
        if (!is_array($images) || !isset($images[0]) || !is_string($images[0]) || $images[0] === '') {
            return null;
        }
        return $images[0];
    }

    private function dateString($value): ?string
    {
        if ($value === null || $value === '') return null;
        if ($value instanceof \MongoDB\BSON\UTCDateTime) {
            return $value->toDateTime()->format('Y-m-d H:i:s');
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        return (string) $value;
    }

    private function isStoreEnded($store): bool
    {
        if (is_null($store)) return false;
        $end = $store->end_datetime ?? null;
        return $end !== null && Carbon::parse($end)->isPast();
    }
}
