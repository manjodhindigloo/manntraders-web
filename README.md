# Inventory Management – web panel (PHP)

A PHP website version of the inventory mobile app. It uses the same Firebase project, so anything changed here shows up in the app straight away, and the other way round.

| Page | Store admin | Store staff |
|---|---|---|
| **Dashboard**: product count, brands, categories, this month's additions, purchase value (total, and by brand and category), recent products, category chart, top brands | ✔ | ✔ (no purchase value) |
| **Products**: search by name, model or brand; brand and category filters; sort; pages; export to CSV | ✔ + select and delete | ✔ view only, no purchase prices |
| **Product page**: details, prices and margin; QR label to print or download as PNG (same QR as the app) | ✔ + edit/delete | ✔ |
| **Add / edit product**: same form as the app (fixed price or % markup, discount, live final price, "Other…" brand or category) | ✔ | – |
| **Brands & categories**: turn defaults on or off; add, rename or delete your own (same data as the app's Manage screens) | ✔ | – |
| **Add/Update Bulk Products**: upload a brand's PDF/Excel price list → new products added, purchase & selling prices updated (markup %, rounded up to ₹10) | ✔ | – |
| **Store settings**: change the store name (shown on the website and in the mobile app) | ✔ | – |
| **Export file as .pdf or .xlsx**: pick a category (or all), check the list, untick columns and change selling prices *for the file only* (all at once: purchase price + % or + ₹ margin; or one by one) (Firebase is never changed), then download | ✔ | – |
| **Scan QR**: phone or laptop camera, or type a model number | ✔ | ✔ |

Super admins can't log in here; they keep using the app.

## How it works and why it's safe

There is **no service account and no secret file**. PHP signs the admin in through Firebase Auth's REST API and makes every Firestore read and write with **that admin's own login**. Your existing `firestore.rules` therefore apply exactly as they do in the app:

- Only active `store_admin` users of an active store can add or update products.
- Admins can only write to **their own** store.
- `createdAt` and `UpdatedAt` are set by Firebase's server time, as the rules require.

The import follows the same rules as the app's "Import Products (.xlsx)" screen: the same columns, the same document IDs (model number in upper case), and the same price clean-up and final price calculation. It saves the same fields.

## Requirements

- PHP **8.1 or newer** with the `curl`, `zip`, `simplexml` and `mbstring` extensions. These are standard on almost every host and cPanel server.
- The `data/` and `cache/` folders must be writable by PHP. `data/profiles` holds the brand profiles; `cache/` holds a 60-second copy of the product list to save Firestore reads. The site still works if it isn't writable; it just reads Firestore more often.
- HTTPS. Use a free Let's Encrypt certificate; most hosting panels have a one-click option.
- No database, no Composer and no Node.

## Install

1. **Get the Firebase Web API key.** In the Firebase console, open project `easyenglish-9eb6e` and go to ⚙ Project settings → General. If there's no Web app yet, click "Add app" → Web (`</>`) and register one; you don't need Firebase Hosting. Copy the **Web API Key**.
   - If the key is restricted in Google Cloud Console → APIs & Services → Credentials, it must allow the **Identity Toolkit API**, the **Token Service API** and the **Cloud Firestore API**. If you add a "Website" restriction, leave it off: requests come from your server, not a browser.
2. **Upload the files.** Put the contents of this `php_web` folder on your server, for example in `public_html/bulk/` or on a subdomain such as `upload.yourdomain.com`.
3. **Create the config.** Copy `config.sample.php` to `config.php` and paste the API key into `firebase_api_key`.
4. Open the site in a browser and log in with a store admin account.

### Apache / cPanel / LiteSpeed
The included `.htaccess` files block direct access to `config.php` and `src/`. Nothing else is needed.

### Nginx
Add this to the server block:
```nginx
location ~ ^/(src/|cache/|data/|config\.php|config\.sample\.php|README\.md) { deny all; }
client_max_body_size 12m;
```

### Upload size
The default limit is 10 MB or 5,000 rows per file. You can change both in `config.php`. If big files fail, raise PHP's `upload_max_filesize` and `post_max_size` (to about 12M) and `max_execution_time` (to 600) in your hosting panel's PHP settings.

## File format

Row 1 must contain the column names, in any order. Names are matched loosely, so `Model Number`, `model_number` and `modelNumber` all work.

| Column | Required | Notes |
|---|---|---|
| modelNumber | ✔ | Becomes the product ID (upper case; spaces and symbols become `_`) |
| name | ✔ | |
| brand | ✔ | |
| category | ✔ | |
| sellingPrice | ✔ | `₹`, commas and spaces are removed |
| purchasePrice | | |
| discount | | Defaults to 0 |
| finalPrice | | Calculated as sellingPrice − discount if left empty |
| description, purchaseDate, warrantyPeriod, remarks | | Excel dates are saved as YYYY-MM-DD |

If the workbook has a sheet named **Products**, that sheet is used; otherwise the first sheet. Old `.xls` files must first be saved as `.xlsx`. The site has a **Download template** button.

## Add/Update Bulk Products (brand price lists)

Each store admin keeps their own **brand profiles**. A profile says which column of that brand's price list fills which field: model number, name, purchase price, category, and so on. A ready-made **Sunflame** profile is one click away:

| Our field | Sunflame column |
|---|---|
| modelNumber | SAP CODE |
| name | MATERIAL DESCRIPTION |
| purchasePrice | RETAILER PRICE WITH GST |
| category | SUB CATEGORY (written in normal case, e.g. "Built In Hob") |
| *check only* | RETAILER BASIC (with-GST ÷ basic must look like a GST rate, otherwise the row is skipped as possibly misread) |

**Categories from the consolidated category guide** (ready-made profiles; existing profiles are upgraded once, only where the category is still the old "Refrigerator" / "Washing Machine" or empty, so names you typed stay):

| Brand | List category | Category |
|---|---|---|
| IFB | FL / TL | Front Load Washing Machine / Top Load Washing Machine |
| IFB Microwave | MWO (Convection, Solo, Grill) | Microwave Oven |
| Voltas Beko | DIRECT COOL REFRIGERATOR | Single Door Refrigerator |
| Voltas Beko | FROST FREE | Double Door Refrigerator; RSB… and R4D… models → Side-by-Side Refrigerator |
| Voltas Beko | SEMI-AUTO / FULLY AUTO WASHING MACHINE | Semi Automatic / Top Load Washing Machine |
| Voltas Beko | DISHWASHER / MICROWAVE | Dishwasher / Microwave Oven |
| Whirlpool | DIRECT COOL / FROST FREE | Single Door / Double Door Refrigerator |
| Whirlpool | SEMI AUTOMATIC | Semi Automatic Washing Machine |
| Whirlpool | FULLY AUTOMATIC | Top Load Washing Machine; FL XS… and FL XO… → Front Load Washing Machine |
| Whirlpool | MICRO WAVE | Microwave Oven |

**Split a category by model** (profile editor): within one list category, products whose model number or name contains a word move to another category. That's how Frost Free side-by-side models and Whirlpool's front loaders are separated.

**One name for Built In Hob:** "Build In Hob", "Build-in Hob", "Built-in Hob" and "Built In Hob" are all treated as **Built In Hob**. New and edited products and price-list imports save that name. The product form, filters and dashboard show it once, and the filter finds products saved under any of the spellings. To rewrite older products, use "Also set these categories on products already in your store" when uploading a price list, or edit the product. Spellings are listed in `Store::CATEGORY_ALIASES`. **Temporary clean-up button** (hidden; turn it on with `'show_fix_spellings' => true` in config.php — Brands & categories → Categories, store admins): **Fix Built In Hob spellings** rewrites the category of every product of the store that uses another spelling. It also renames (or removes duplicate) store categories, and switches the default "Build In Hob" off for the store, adding "Built In Hob" as a store category if needed, so the app lists the right name too. Running it again changes nothing.

**Sunflame categories** (both Sunflame profiles): Cooker Hoods → Kitchen Chimney, Glass Cooktops → Gas Stove, Built-in Hobs → Built In Hob, Hobtops → Gas Stove. Existing Sunflame profiles get these once; names you typed yourself are kept.

A ready-made **Sunflame Excel** profile reads Sunflame lists in the app's own columns (e.g. *Sunflame_Price_List_Pages_1_to_14.xlsx*: modelNumber | name | brand | category | description | purchasePrice | sellingPrice | remarks). Model number, name, purchase price, category and description are used as they are. The list's sellingPrice can be used with "Use the list's selling price", and remarks are ignored. Its model numbers (e.g. `ULTIMA 90 BLDC`) are different from the PDF's SAP codes, so a product that's in both lists is saved twice.

A ready-made **Glen** profile is also available. Glen's lists have no code column, so:

| Our field | Glen column |
|---|---|
| modelNumber | Product (full name, saved in capitals, e.g. `LPG STOVE 1031 XL SS HF BB`; LPG and PNG versions are different products) |
| name | Product |
| purchasePrice | Dealer Cost (includes GST) |
| sellingPrice *(optional)* | Customer Pays |
| category | **(Group heading)**: the heading row above each group, e.g. "Cook Tops - Glass Top", "Island Hoods" |
| *check only* | Dealer Margin (Customer Pays − Dealer Margin must equal Dealer Cost, ₹1 rounding allowed) |

If Glen renames a product in a later list, it shows up as a new product.

Glen's list has about 50 group headings. The Glen profile maps each one to a category, following *Category Mapping – Punjab Dealer List (Sept 2026)*:

| Glen groups | Category |
|---|---|
| Hobs…, Hob Tops…, Built-in-Hobs Induction, Hobtops & Built-in-Hobs | Built In Hob |
| Cook Tops…, Free Standing Hob | Gas Stove |
| Hob Top Induction, Induction Cooker | Induction Cooktop |
| Built-in-Ovens | Microwave Oven |
| Cooking Ranges - Indian | Cooking Range |
| Chimneys…, Hoods… | Kitchen Chimney |
| Toasters / Steam Cooker / Food Preperation | Sandwich Maker / Electric Pressure Cooker / Food Processor |
| Oven Toaster Griller / Tandoor / Kettles / Coffee Machines | OTG (Oven Toaster Griller) / Electric Tandoor / Electric Kettle / Coffee Maker |
| Air Fryer / Air Purifier | Air Fryer / Air Purifier |
| Online Rates only for Trade, SA Online | **(by product name)** — see below |

These are in the profile's *Category names* table, where you can change any of them. A name you typed there yourself is never overwritten.

**(by product name):** the two groups with mixed products get each product's category from its name, using the profile's *Category from the product name* rules (first match wins). For example Hood → Kitchen Chimney, Kettle → Electric Kettle, Fryer → Air Fryer, Mixer, Grinder, Chopper, Blender or Juicer → Food Processor, Hot Plate or Infrared → Electric Cooktop, Dosa Maker → Roti Maker. Anything else goes to **Other**: warmer plates, soup maker, bread maker, multi cook.

The *Group categories by word* rules only catch headings Glen adds in later lists (e.g. a new "Hob…" heading → Built In Hob).

**Category tick boxes (every brand):** the check page lists the list's categories, after renaming, with product counts. Untick one you don't sell (e.g. "Cooking Ranges - Indian") and its products are skipped. They're not added or changed, and products you already have stay as they are. Your choice is remembered for the next upload of that brand. Tick **Also set these categories on products already in your store** to fix categories saved by earlier uploads. Those products are then listed as changes (old → new category) and only their category is written. Prices are written only if they changed too.

A ready-made **Whirlpool** profile is available too, for lists like *Whirlpool_Price_List_26_Oct_2026.xlsx*:

| Our field | Whirlpool column |
|---|---|
| modelNumber | Model (e.g. `73566`) |
| name | Product |
| purchasePrice | NLC (net landing cost) |
| category | Category, renamed to the app's categories: Direct Cool / Frost Free → **Refrigerator**, Semi / Fully Automatic → **Washing Machine**, Micro Wave → **Microwave Oven** (editable in the profile's rename table) |

Whirlpool lists have no selling-price column, so the selling price always uses the markup %. The sheet itself doesn't mention Whirlpool. If "Whirlpool" isn't in the file name either (e.g. `Book1.xlsx`), the profile is still picked when its columns match and no other profile does; the preview then asks you to confirm the brand.

A ready-made **Voltas Beko** profile handles lists like *Voltas_Beko_Price_List_01_Dec_2026.xlsx*. That list has no product-name column, so the name is **built from several columns**:

| Our field | Voltas Beko column |
|---|---|
| modelNumber | MODEL (e.g. `RDC-208D1-1D0-XIR`; rows like `… -WSE /BSE` cover two colours and are kept as one product) |
| name | Category + CAP/STAR + COLOR → "Direct Cool Refrigerator 175L 1★ Inox", "Frost Free Refrigerator 230L 1★ Inox" |
| purchasePrice | NLC (incl. GST) |
| category | Category → Refrigerator / Washing Machine / Dishwasher / Microwave Oven |
| description | Features / Description |
| warrantyPeriod | WRNT (e.g. `1+9`) |
| remarks | Remarks |

Any profile can build the name from up to 3 columns: pick them under *Product name* in the profile. Tick *Write product names in normal case* to tidy capitals. When the category is part of the name and it was renamed, missing words are added ("FROST FREE" + Refrigerator → "Frost Free Refrigerator …").

**Name pattern:** instead of picking columns you can type a pattern with column names in `{ }`, e.g. `Front Load Washing Machine {KG} Kg {MODEL}`. To turn short codes into words, list them after a colon: `{PRODUCT: FL=Front Load, TL=Top Load}` writes "Front Load" for FL and "Top Load" for TL (other values are used as they are). Words you type in mixed case (like "Kg") are kept as typed. A pattern that names a column the list doesn't have is refused when you save. Re-uploads only update prices, so changing the pattern later doesn't rename products already in the store.

A ready-made **IFB** profile handles both the front load and top load lists (*IFB_Front_Load_Washing_Machine_Price_List.xlsx*, *IFB_Top_Load_Washing_Machine_Price_List.xlsx* — PRODUCT | MODEL | KG | MRP | DP):

| Our field | IFB column |
|---|---|
| modelNumber | MODEL (e.g. `SERENA MBN 7012 CMS`) |
| name | pattern `IFB Washing Machine {PRODUCT: FL=Front Load, TL=Top Load} {MODEL} {IFB KG} Kg` → "IFB Washing Machine Top Load TL701MG1S 7 Kg", "IFB Washing Machine Front Load Serena MBN 7012 CMS 7 Kg" |
| purchasePrice | DP (dealer price) |
| category | PRODUCT: `FL` (and `TL`) → Washing Machine |
| sellingPrice | purchase + markup %, rounded up to ₹10 (MRP is ignored) |

`{IFB KG}` reads the capacity from the two digits after the model's letters: 60–95 get a decimal point (`70` = 7.0 kg, `85` = 8.5 kg); 10–15 are whole kilograms, because IFB drops the decimal from 10 kg up (`10` = 10 kg, `12` = 12 kg). Any other number isn't guessed. TL**70**1MG1S → 7, TL**12**1RB2SID → 12, Serena MBN **70**12 CMS → 7, Executive Plus VSG **11**14 → 11. When the code can't be read this way, the list's KG column is used. Earlier ready-made IFB profiles are upgraded automatically (only if their pattern was never edited). Adding a ready-made profile replaces your own profile of the same brand for the same list layout. You don't have to add ready-made profiles first: when none of your profiles fits an upload and a ready-made one does (its brand is in the file name or the file), it is added for you and the preview opens. If the file doesn't name the brand (e.g. `Book1.xlsx`) but its columns match a ready-made profile, the setup page opens already filled in from that profile: just check it and save.

A second ready-made IFB profile, **IFB Microwave**, handles *IFB_Microwave_Price_List.xlsx* (Product | SAP Description | CAT | LTR | MRP | New DP):

| Our field | IFB Microwave column |
|---|---|
| modelNumber | SAP Description, with "MICROWAVE OVEN" / "MICRO WAVE OVEN" removed → `20BC4`, `20PM-MEC2` |
| name | pattern `{CAT} Microwave Oven {LTR} L {Model number}` → "Convection Microwave Oven 20 L 20BC4", "Solo Microwave Oven 20 L 20PM-MEC2" |
| purchasePrice | New DP |
| category | Product: `MWO` → Microwave Oven |

**One brand, several layouts:** a brand can have more than one profile. Give each a *Profile name* (e.g. "IFB Washing Machine", "IFB Microwave"). When you upload, the profile whose columns match the file is picked. *Remove these words from model numbers* cleans model numbers that include the product type, and `{Model number}` in a name pattern is that cleaned model number (its capitals are kept as they are).

**Brand spelling:** new products reuse the spelling your store already uses for that brand, e.g. "VOLTAS beko" from the app's brand list. This avoids the same brand appearing twice in filters.

**Selling price, chosen at each upload:** either *purchase + markup %* (rounded up to ₹10), or *the list's own selling price* (e.g. Glen's Customer Pays, used as printed). The second option works for profiles that have a selling-price column. You can switch on the preview page, and the profile remembers your last choice.

**Glen's complete dealer list (.xls, several sheets)** is supported too, e.g. *Punjab Dealer List Sept 2026*: Cooking Ranges & Built-in, Chimneys, Cook tops, LA Online, SA Std, SA Online.
- **Old Excel files (.xls)** are read by a small built-in reader (`src/XlsReader.php`); no extra PHP extensions are needed.
- **Every sheet is read.** Two-line headings ("Customer" / "Pays") are joined, and sheets with slightly different headings (e.g. "Customer Price", "Net realisation") are lined up by column position.
- **Choose which sheets to include** on the preview page, e.g. untick the *Online* sheets. The profile remembers the choice for next time.
- **Prices are kept in whole rupees:** Glen's Excel stores 4677.4 and 5846.75, and they're saved as 4677 and 5847, the same as Glen's printed list.
- Sheets without group headings use the sheet name as the group.

**Group headings:** in Excel and CSV lists, a row with only one text cell is treated as a group heading. It appears as a **(Group heading)** column that can be used as the category.

**Category names:** each profile has a rename table listing every category found in the brand's list, e.g. `STORAGE` → `Geyser / Water Heater` or `BUILT IN HOB` → `Build In Hob`. Leave a row blank to keep the brand's name in normal case. Renames apply to new products; existing products keep their category. Open it from the profile's **Edit** button, or from **Rename categories** on the preview page.

**Each upload:** pick the file → the brand is detected → enter the markup % → preview → apply.
- Selling price = purchase + markup %, **rounded up to the next ₹10** (set per profile). Final price = selling − the product's existing discount.
- **New products** are added with `added: auto`.
- **Existing products** (matched by model number, ignoring case, spaces and symbols; every copy if a model appears twice) get only purchase, selling and final price updated. Names, categories and discounts are kept.
- Products **not in the list are left untouched**; they're shown for information only.
- PDFs must be digital, not scanned. Excel (.xlsx) and CSV work too. For a new brand, upload its list and match the columns once; the page guesses the likely columns for you.

Profiles are stored as JSON files in `data/profiles/` on your server, one per admin. That folder must be writable by PHP and is blocked from the web. Back it up with the site.

Upload formats: PDF, Excel (.xlsx and old .xls) and CSV. PDF reading uses the bundled [smalot/pdfparser](https://github.com/smalot/pdfparser) (LGPL-3.0, in `src/vendor/Smalot`). It needs the PHP `zlib` and `iconv` extensions, which are standard.

## Firebase security rules

Products work with the `firestore.rules` in this repo. Brands & categories use `defaultBrands`, `defaultCategories`, `stores/{store}/brands`, `stores/{store}/categories` and `stores/{store}/catalogPreferences`. If your deployed rules don't allow those, the page shows the app's built-in list and a warning, and everything else keeps working.

### Renaming the store

The `firestore.rules` in the app repo only lets the super admin change a store, and only its on/off switch. To let store admins rename their own store, replace the `allow update` line inside `match /stores/{storeId}` in **Firebase console → Firestore Database → Rules** with:

```
allow update: if (isSuperAdmin()
      && request.resource.data.diff(resource.data).affectedKeys().hasOnly(['isActive'])
      && request.resource.data.isActive is bool)
  || (isStoreAdmin(storeId)
      && request.resource.data.diff(resource.data).affectedKeys()
           .hasOnly(['storeName', 'originalName', 'StoreNameUpdatedAt'])
      && request.resource.data.storeName is string
      && request.resource.data.storeName.size() >= 2
      && request.resource.data.storeName.size() <= 60
      && request.resource.data.StoreNameUpdatedAt == request.time
      && (request.resource.data.get('originalName', '') == resource.data.get('originalName', '')
          || (resource.data.get('originalName', '') == ''
              && request.resource.data.originalName == resource.data.storeName)));
```

What a rename saves in `stores/{storeId}`:
- `storeName`: the new name.
- `originalName`: the name the store had before its **first** rename, i.e. the name the super admin created it with. It's written only when the field is missing or empty, and never changed afterwards. The rule above enforces this too.
- `StoreNameUpdatedAt`: server time of the latest rename.

Edit the rules in the console rather than deploying the repo's `firestore.rules` file: your live rules already differ from it. For example, the app's super-admin screen creates stores, which the repo file doesn't allow.

## Known limitation

Under the current `firestore.rules`, updates need the product to have a `createdAt` field. Very old products created before that field existed can't be updated from here. The site says so clearly; edit those products in the app instead.

## Files

```
index.php         → login or dashboard
login.php         → Firebase email/password login + role/store checks
dashboard.php     → overview
products.php      → list, search, filters, sort, CSV export
product.php       → details + QR label (print / PNG)
product_edit.php  → add / edit product
product_delete.php→ delete one or many
catalog.php       → brands & categories
pricelists.php    → Add/Update Bulk Products: upload a brand price list + your brand profiles
pricelist_profile.php → set up / edit a brand profile (column map)
pricelist_preview.php → check new / changed / unchanged before applying
pricelist_apply.php   → saves the selected changes
export.php        → PDF / Excel export of one category or all products (fonts for the PDF are in src/fonts)
scan.php          → camera QR scanner / lookup (hidden unless 'show_scan' => true in config.php)
                    'show_fix_spellings' => true shows the Fix Built In Hob spellings button
upload.php        → old address, redirects to Add/Update Bulk Products
src/              → Firebase REST client, Store data layer, xlsx/csv reader, import rules
assets/           → CSS, JS; assets/vendor has the QR libraries (MIT / Apache-2.0)
cache/            → short product-list cache (not web-accessible)
data/profiles/    → brand profiles, one JSON file per store admin (not web-accessible)
```
