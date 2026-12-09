# Dwell Coffee POS

A point-of-sale and shop-management application for Dwell Coffee. It includes order processing, menu and inventory management, stock and waste tracking, sales reports, staff administration, and equipment records.

## Technology

- **Frontend:** Vue 3, Vite, Axios
- **Backend:** Laravel, PHP 8.3+
- **Database:** SQLite for local development; PostgreSQL is supported for deployment

## Local development

### Backend

In PowerShell:

```powershell
cd backend
composer install
Copy-Item .env.example .env
```

Configure the database values in `backend/.env`, then run:

```powershell
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

### Frontend

Set the API base URL in `frontend/.env.local`:

```env
VITE_API_URL=http://127.0.0.1:8000/api
```

Then start the frontend:

```powershell
cd frontend
npm install
npm run dev
```

For deployment, set `VITE_API_URL` to the deployed backend URL ending in `/api`.

## API

The API base path is `/api`. Except for login, endpoints require a Sanctum bearer token:

```http
Authorization: Bearer <token>
Accept: application/json
```

Login with `POST /api/login` using `employee_no` and `password`. The response contains a token to use for subsequent requests. Routes marked **Owner** also require the authenticated user to have the owner role. Validation errors return HTTP `422`.

| Method | Endpoint | Access | Purpose |
|---|---|---|---|
| `POST` | `/login` | Public | Sign in and receive a bearer token |
| `POST` | `/logout` | Authenticated | Revoke the current token |
| `GET` | `/menu-items` | Authenticated | List menu items and recipes |
| `POST` | `/menu-items` | Owner | Create a menu item |
| `PUT` | `/menu-items/{menuItem}` | Owner | Update a menu item and optionally its recipes |
| `PUT` | `/menu-items/{menuItem}/recipe` | Owner | Replace a menu item's recipes |
| `PATCH` | `/menu-items/{menuItem}/toggle` | Owner | Toggle menu item availability |
| `GET` | `/orders?today=true` | Authenticated | List up to 50 orders; `today=false` includes older orders |
| `POST` | `/orders/sync` | Authenticated | Submit one order or a batch of offline orders |
| `PATCH` | `/orders/{order}/void` | Authenticated | Void an order and restore its recipe stock |
| `GET` | `/stock-items` | Authenticated | List stock, batches, and recent counts |
| `GET` | `/stock-movements` | Authenticated | List recent stock movements |
| `POST` | `/stock-items` | Owner | Create a stock item |
| `POST` | `/stock-items/{stockItem}/stock-in` | Owner | Add a stock batch |
| `PATCH` | `/stock-items/{stockItem}/count` | Authenticated | Record a physical stock count |
| `PATCH` | `/stock-items/{stockItem}/expiry` | Owner | Update expiry and shelf-life details |
| `GET` | `/waste-logs` | Authenticated | List recent waste records |
| `POST` | `/waste-logs` | Authenticated | Record waste and update stock |
| `GET` | `/reports/daily` | Authenticated | Get today's sales summary |
| `GET` | `/reports/analytics?from=YYYY-MM-DD&to=YYYY-MM-DD` | Owner | Get period sales, item, and waste analytics |
| `GET` | `/settings/discounts` | Authenticated | Read discount settings |
| `PUT` | `/settings/discounts` | Owner | Update discount settings |
| `GET` | `/audit-logs` | Owner | List recent audit events |
| `GET` | `/equipment` | Owner | List equipment |
| `POST` | `/equipment` | Owner | Add equipment; accepts an optional multipart photo |
| `GET` | `/users` | Owner | List staff |
| `POST` | `/users` | Owner | Create a staff account |
| `PATCH` | `/users/{user}/toggle-active` | Owner | Activate or deactivate a staff account |
| `PATCH` | `/users/{user}/reset-password` | Owner | Reset a staff password |
| `GET` | `/recovery-packs` | Owner | List recovery packs |
| `GET` | `/recovery-packs/estimate` | Owner | Calculate the recovery estimate |
| `POST` | `/recovery-packs/generate` | Owner | Generate a recovery pack; optional JSON field: `send_email` |
| `POST` | `/recovery-packs/{recoveryPack}/retry-email` | Owner | Retry sending a recovery pack |
| `GET` | `/recovery-packs/{recoveryPack}/download` | Owner | Download a recovery pack |
| `GET` | `/settings/recovery` | Owner | Read recovery settings |
| `PUT` | `/settings/recovery` | Owner | Update recovery settings |

Example order sync body:

```json
{
  "orders": [
    {
      "client_order_id": "client-generated-unique-id",
      "items": [
        {
          "menu_item_id": 1,
          "quantity": 2,
          "unit_price": 120
        }
      ],
      "total": 240,
      "payment_method": "cash"
    }
  ]
}
```

## Database schema

The schema is managed by Laravel migrations in `backend/database/migrations/`.

| Table | Purpose and key relationships |
|---|---|
| `users` | Staff accounts; `employee_no` is unique; roles are `owner` or `cashier` |
| `personal_access_tokens` | Sanctum API tokens |
| `menu_items` | Menu name, category, price, and availability; may reference a stock item |
| `stock_items` | Inventory balances, units, costs, and expiry settings |
| `stock_batches` | Stock receipts and remaining quantities; belongs to a stock item |
| `stock_counts` | Physical count history; belongs to a stock item |
| `menu_item_recipes` | Ingredient quantities for menu items; links menu items to stock items |
| `stock_movements` | Inventory movement history; belongs to a stock item |
| `orders` | Orders keyed by UUID; records cashier, payment, discounts, total, and void details |
| `order_items` | Order lines; belongs to an order and menu item |
| `waste_logs` | Waste records; optionally references a stock item |
| `equipment` | Equipment register, valuation, and optional photo path |
| `settings` | Key/value settings such as discounts and recovery configuration |
| `audit_logs` | Records administrative actions |
| `backups` | JSON snapshots and checksums for the backup feature |
| `recovery_packs` | Metadata for generated recovery-pack files |
| Framework tables | Laravel migrations, sessions, cache, and queue tables |

### Relationships

- A menu item can have multiple recipe rows; each recipe row references a stock item.
- Stock items can have batches, counts, and movement records.
- Orders have order-item rows. Order items reference menu items.
- Orders reference the staff account that handled the sale.
- Waste records may retain their item name even if the linked stock item is later removed.

> **Backup limitation:** The application backup snapshots include menu items, stock items, and equipment—not a complete copy of orders, users, settings, or all other tables. Keep an independent database backup for production.

## Deployment notes

- Configure the backend with the production database connection and credentials.
- Configure the frontend `VITE_API_URL` with the deployed backend API URL.
- Uploaded equipment photos use backend storage; use persistent or cloud storage if uploaded files must survive container replacement.
- Avoid `php artisan migrate:fresh` on a live database unless you intend to erase its tables and data.
