<?php

declare(strict_types=1);

namespace Whity\OpenAPI;

/**
 * Route and component schemas for what a workspace sells and when it is open
 * (WHIT-1520, design section 45 §6.5). Kept apart from {@see CoreApiSchemas},
 * which merges these in.
 *
 * MCP: every route with a permission is a tool in the `core.catalogue`
 * toolset. No write declares an undo, so an agent's change is always a
 * proposal its person approves.
 */
final class CatalogueApiSchemas
{
    /** @return list<array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}> */
    public static function routes(): array
    {
        $tags = ['catalogue'];
        $listing = self::data(SchemaBuilder::ref('CatalogueListing'));
        $section = self::data(SchemaBuilder::ref('CatalogueSection'));
        $group = self::data(SchemaBuilder::ref('CatalogueAddonGroup'));
        $hours = self::data(SchemaBuilder::ref('OpeningHours'));
        $promotion = self::data(SchemaBuilder::ref('CataloguePromotion'));
        $notFound = [404 => self::error('Not found')];
        $bad = [422 => self::error('A value that doesn\'t look right')];
        $deleted = [200 => self::json('Gone', self::data(self::object(['deleted' => self::bool()], ['deleted'])))];
        $public = [429 => self::error('Too many requests; Retry-After says when'), 404 => self::error('This menu is not available')];
        $workspace = ['name' => 'workspace', 'in' => 'path', 'required' => true, 'description' => 'The workspace\'s @handle, without the @.', 'schema' => ['type' => 'string']];
        $image = ['description' => 'The photo', 'content' => ['image/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]]];

        return [
            self::route('GET', '/api/catalogue/listings', 'catalogue:read', [
                'summary' => 'List what is sold',
                'description' => 'In the menu\'s order: by section, then place.',
                'tags' => $tags,
                'parameters' => [
                    self::param('q', 'string', 'Words in the name, in any language.'),
                    self::param('status', 'string', 'draft, live, sold_out, hidden, or a plugin\'s state.'),
                    self::param('category_id', 'integer', 'Only this section of the menu.'),
                    self::param('page', 'integer', 'From 1.'),
                    self::param('per_page', 'integer', '50 by default, up to 200.'),
                ],
                'responses' => [200 => self::json('The listings', self::object([
                    'data' => self::listOf('CatalogueListing'), 'pagination' => SchemaBuilder::ref('Pagination'),
                ], ['data', 'pagination']))] + self::auth(),
            ]),
            self::route('POST', '/api/catalogue/listings', 'catalogue:write', [
                'summary' => 'Add something to sell',
                'description' => 'A draft until it is put on sale. Send `item_id` for an item in Inventory; or only a `name` and a `price_minor`, and the item is made too (that needs inventory:write).',
                'tags' => $tags,
                'request' => 'CatalogueListingRequest',
                'responses' => [201 => self::json('The listing', $listing)] + $bad + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/listings/{id:\d+}', 'catalogue:read', [
                'summary' => 'Get one thing that is sold',
                'description' => 'With `steps`: what you may do with its state now.',
                'tags' => $tags,
                'responses' => [200 => self::json('The listing', $listing)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/catalogue/listings/{id:\d+}', 'catalogue:write', [
                'summary' => 'Change a listing',
                'description' => 'Fields left out keep their value. A `name` or `description` of null goes back to the item\'s. Its currency never changes, and its state has its own steps.',
                'tags' => $tags,
                'request' => 'CatalogueListingUpdateRequest',
                'responses' => [200 => self::json('The listing', $listing)] + $bad + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/catalogue/listings/{id:\d+}', 'catalogue:write', [
                'summary' => 'Take a listing off the menu for good',
                'description' => 'The item stays in Inventory. To bring it back later, hide it instead.',
                'tags' => $tags,
                'responses' => $deleted + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/catalogue/listings/{id:\d+}/status', 'catalogue:write', [
                'summary' => 'Put a listing on sale, mark it sold out or hide it',
                'description' => 'One step from the state it is in; `steps` on the listing names them. A plugin or the listing\'s own rule may refuse (409), and of two people at once one wins.',
                'tags' => $tags,
                'request' => 'CatalogueListingStepRequest',
                'responses' => [200 => self::json('The listing', $listing), 409 => self::error('Not possible from its state, or refused; `code` says which')] + $bad + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/listings/{id:\d+}/history', 'catalogue:read', [
                'summary' => 'What happened to a listing',
                'description' => 'Every change of its state, oldest first.',
                'tags' => $tags,
                'responses' => [200 => self::json('The changes', self::object(['data' => self::listOf('CatalogueListingChange')], ['data']))] + $notFound + self::auth(),
            ]),
            self::route('POST', '/api/catalogue/listings/{id:\d+}/photos', 'catalogue:write', [
                'summary' => 'Add a photo',
                'description' => 'Multipart, with the photo in `file`: JPEG, PNG or WebP, up to 10 MB; up to 10 a listing. The first is the one the menu shows.',
                'tags' => $tags,
                'responses' => [201 => self::json('The listing', $listing)] + $bad + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/catalogue/listings/{id:\d+}/photos/{photo_id:\d+}', 'catalogue:write', [
                'summary' => 'Describe a photo or move it',
                'tags' => $tags,
                'request' => 'CataloguePhotoUpdateRequest',
                'responses' => [200 => self::json('The listing', $listing)] + $bad + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/catalogue/listings/{id:\d+}/photos/{photo_id:\d+}', 'catalogue:write', [
                'summary' => 'Remove a photo',
                'tags' => $tags,
                'responses' => [200 => self::json('The listing', $listing)] + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/photos/{id:\d+}', 'catalogue:read', [
                'summary' => 'A photo\'s bytes',
                'tags' => $tags,
                'responses' => [200 => $image] + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/categories', 'catalogue:read', [
                'summary' => 'List the menu\'s sections',
                'tags' => $tags,
                'responses' => [200 => self::json('The sections, in order', self::object(['data' => self::listOf('CatalogueSection')], ['data']))] + self::auth(),
            ]),
            self::route('POST', '/api/catalogue/categories', 'catalogue:write', [
                'summary' => 'Add a section to the menu',
                'tags' => $tags,
                'request' => 'CatalogueSectionRequest',
                'responses' => [201 => self::json('The section', $section)] + $bad + self::auth(),
            ]),
            self::route('PATCH', '/api/catalogue/categories/{id:\d+}', 'catalogue:write', [
                'summary' => 'Rename a section or move it',
                'tags' => $tags,
                'request' => 'CatalogueSectionUpdateRequest',
                'responses' => [200 => self::json('The section', $section)] + $bad + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/catalogue/categories/{id:\d+}', 'catalogue:write', [
                'summary' => 'Delete a section',
                'description' => 'What was in it stays on the menu, without a section.',
                'tags' => $tags,
                'responses' => $deleted + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/addon-groups', 'catalogue:read', [
                'summary' => 'List the add-ons',
                'description' => 'Groups of choices, such as Milk. Any listing can use any group.',
                'tags' => $tags,
                'responses' => [200 => self::json('The groups', self::object(['data' => self::listOf('CatalogueAddonGroup')], ['data']))] + self::auth(),
            ]),
            self::route('POST', '/api/catalogue/addon-groups', 'catalogue:write', [
                'summary' => 'Add a group of add-ons',
                'description' => 'Priced in the workspace\'s currency. `min_choices` of 1 or more makes it a question the customer must answer.',
                'tags' => $tags,
                'request' => 'CatalogueAddonGroupRequest',
                'responses' => [201 => self::json('The group', $group)] + $bad + self::auth(),
            ]),
            self::route('PATCH', '/api/catalogue/addon-groups/{id:\d+}', 'catalogue:write', [
                'summary' => 'Change a group of add-ons',
                'description' => 'For every listing that uses it. `choices`, when sent, is the whole list: one with an `id` changes, one without is added, one left out goes.',
                'tags' => $tags,
                'request' => 'CatalogueAddonGroupUpdateRequest',
                'responses' => [200 => self::json('The group', $group)] + $bad + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/catalogue/addon-groups/{id:\d+}', 'catalogue:write', [
                'summary' => 'Delete a group of add-ons',
                'description' => 'What used it no longer offers it.',
                'tags' => $tags,
                'responses' => $deleted + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/settings', 'catalogue:read', [
                'summary' => 'The menu\'s settings',
                'tags' => $tags,
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('CatalogueSettings')))] + self::auth(),
            ]),
            self::route('PATCH', '/api/catalogue/settings', 'settings:write', [
                'summary' => 'Put the menu online or take it down',
                'tags' => $tags,
                'request' => 'CatalogueSettingsRequest',
                'responses' => [200 => self::json('The settings', self::data(SchemaBuilder::ref('CatalogueSettings')))] + $bad + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/promotions', 'promotions:read', [
                'summary' => 'List coupons and offers',
                'description' => 'Newest first, each with how often it was used and how much it took off. `conditions` are what plugins add that a promotion may ask for.',
                'tags' => $tags,
                'parameters' => [self::param('page', 'integer', 'From 1.'), self::param('per_page', 'integer', '50 by default, up to 200.')],
                'responses' => [200 => self::json('The promotions', self::object([
                    'data' => self::listOf('CataloguePromotion'),
                    'conditions' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'label' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]], ['key', 'label'])],
                    'pagination' => SchemaBuilder::ref('Pagination'),
                ], ['data', 'conditions', 'pagination']))] + self::auth(),
            ]),
            self::route('POST', '/api/catalogue/promotions', 'promotions:write', [
                'summary' => 'Make a coupon or an offer',
                'description' => 'A `code` people type, an `automatic` offer everybody gets, or `free_delivery` with a code or without. On one order at most one takes money off and one pays for delivery: whichever takes most off.',
                'tags' => $tags,
                'request' => 'CataloguePromotionRequest',
                'responses' => [201 => self::json('The promotion', $promotion)] + $bad + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/promotions/{id:\d+}', 'promotions:read', [
                'summary' => 'Get a coupon or offer',
                'tags' => $tags,
                'responses' => [200 => self::json('The promotion', $promotion)] + $notFound + self::auth(),
            ]),
            self::route('PATCH', '/api/catalogue/promotions/{id:\d+}', 'promotions:write', [
                'summary' => 'Change a coupon or offer',
                'description' => 'Fields left out keep their value. Its kind and currency never change, and what was already taken off stays.',
                'tags' => $tags,
                'request' => 'CataloguePromotionUpdateRequest',
                'responses' => [200 => self::json('The promotion', $promotion)] + $bad + $notFound + self::auth(),
            ]),
            self::route('DELETE', '/api/catalogue/promotions/{id:\d+}', 'promotions:write', [
                'summary' => 'Remove a coupon or offer',
                'description' => 'What was already taken off stays. To stop it for a while, pause it instead.',
                'tags' => $tags,
                'responses' => $deleted + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/promotions/issued', 'promotions:issued:read', [
                'summary' => 'List coupons given to customers',
                'description' => 'Coupons a plugin or a core feature gave one customer, such as a referral\'s thank-you: newest first, with who has each, what earned it and whether it was used. They are not in the list of coupons and offers.',
                'tags' => $tags,
                'parameters' => [
                    self::param('profile_id', 'integer', 'Only this person\'s.'),
                    self::param('source_type', 'string', 'Only those earned by this, such as referrals.attribution.'),
                    self::param('state', 'string', 'live, used, expired or revoked.'),
                    self::param('page', 'integer', 'From 1.'),
                    self::param('per_page', 'integer', '50 by default, up to 200.'),
                ],
                'responses' => [200 => self::json('The coupons', self::object([
                    'data' => self::listOf('IssuedCoupon'),
                    'pagination' => SchemaBuilder::ref('Pagination'),
                ], ['data', 'pagination']))] + $bad + self::auth(),
            ]),
            self::route('GET', '/api/catalogue/promotions/issued/{id:\d+}', 'promotions:issued:read', [
                'summary' => 'Get a coupon given to a customer',
                'description' => 'To pause or remove it, change it as a coupon: PATCH or DELETE /api/catalogue/promotions/{id}.',
                'tags' => $tags,
                'responses' => [200 => self::json('The coupon', self::data(SchemaBuilder::ref('IssuedCoupon')))] + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/opening-hours/{type:[a-z_]+}/{id:\d+}', 'catalogue:read', [
                'summary' => 'Opening hours',
                'description' => 'Of the `workspace` (id 0), a branch (`ou`) or something sold (`listing`): its `own`, and the ones `in_force`, which for a branch with none are the workspace\'s. With no hours at all it is always open.',
                'tags' => $tags,
                'responses' => [200 => self::json('The hours', $hours)] + $notFound + self::auth(),
            ]),
            self::route('PUT', '/api/opening-hours/{type:[a-z_]+}/{id:\d+}', 'catalogue:write', [
                'summary' => 'Set opening hours',
                'description' => 'Replaces them all. Both lists empty: none of its own.',
                'tags' => $tags,
                'request' => 'OpeningHoursRequest',
                'responses' => [200 => self::json('The hours', $hours)] + $bad + $notFound + self::auth(),
            ]),
            self::route('GET', '/api/public/menu/{workspace}', null, [
                'summary' => 'A workspace\'s menu (public)',
                'description' => 'What is on sale or sold out, with add-ons, photos and hours, and the workspace\'s brand. An unknown workspace, one whose menu is not online, and a host naming another workspace all answer the same 404.',
                'tags' => $tags,
                'parameters' => [$workspace],
                'responses' => [200 => self::json('The menu', self::data(SchemaBuilder::ref('PublicMenu')))] + $public,
            ]),
            self::route('GET', '/api/public/menu/{workspace}/photos/{id:\d+}', null, [
                'summary' => 'A photo from the menu (public)',
                'description' => 'Only while what it shows is on the menu.',
                'tags' => $tags,
                'parameters' => [$workspace],
                'responses' => [200 => $image] + $public,
            ]),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public static function components(): array
    {
        $text = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'By language: {"en": …, "ar": …}.'];
        $textIn = static fn (string $what): array => ['description' => $what . ' Text, or {"en": …, "ar": …}.', 'nullable' => true, 'oneOf' => [self::str(), self::object(['en' => self::str(), 'ar' => self::str()], [])]];
        $price = static fn (string $what): array => self::int() + ['minimum' => 0, 'description' => $what . ' In the currency\'s smallest unit, such as 350 for $3.50.'];
        $time = self::object(['opens' => self::str() + ['description' => 'Such as 08:30.'], 'closes' => self::str() + ['description' => 'At or before `opens`: the next day.']], ['opens', 'closes']);
        $weekly = ['type' => 'array', 'items' => self::object(['weekday' => self::int() + ['minimum' => 1, 'maximum' => 7, 'description' => '1 is Monday, 7 is Sunday.']] + $time['properties'], ['weekday', 'opens', 'closes'])];
        $choice = [
            'id' => self::int(), 'name' => $text, 'price_minor' => $price('Added to the price.'),
            'is_default' => self::bool() + ['description' => 'Chosen already when a customer opens it.'],
            'available' => self::bool() + ['description' => 'False when it has run out.'],
        ];
        $choiceStock = [
            'variant_id' => self::int(true) + ['description' => 'The inventory variant it takes from stock, if any.'],
            'variant_quantity' => self::str(true) + ['description' => 'How much of it, in its own unit.'],
        ];
        $groupFields = [
            'name' => $textIn('Such as Milk.'),
            'min_choices' => self::int() + ['minimum' => 0, 'description' => 'The fewest a customer chooses; 1 or more and they must choose.'],
            'max_choices' => self::int(true) + ['minimum' => 1, 'description' => 'The most; null for no limit.'],
            'choices' => ['type' => 'array', 'items' => self::object([
                'id' => self::int(true) + ['description' => 'One the group has, to change it.'], 'name' => $textIn('Such as Oat milk.'),
                'price_minor' => $choice['price_minor'], 'is_default' => $choice['is_default'], 'available' => $choice['available'],
            ] + $choiceStock, ['name']), 'description' => 'What a customer chooses from, in order; replaces the list.'],
        ];
        $variants = ['type' => 'array', 'items' => self::object([
            'id' => self::int(), 'options' => $text, 'price_minor' => $price('For one.'),
        ], ['id', 'options', 'price_minor']), 'description' => 'What a customer picks from, when there is more than one.'];
        $promotionFields = [
            'code' => self::str(true) + ['description' => 'What people type: 3 to 32 letters and digits, kept in capitals.'],
            'percent_bp' => self::int(true) + ['minimum' => 1, 'maximum' => 10000, 'description' => 'What comes off, in hundredths of a percent: 1250 is 12.5%. This or `amount_minor`.'],
            'amount_minor' => self::int(true) + ['minimum' => 1, 'description' => 'What comes off, in the currency\'s smallest unit. Never more than the order costs.'],
            'listing_ids' => ['type' => 'array', 'items' => self::int(), 'description' => 'Only for these, or anything in `category_ids`. Both empty: everything.'],
            'category_ids' => ['type' => 'array', 'items' => self::int(), 'description' => 'Only for these sections of the menu.'],
            'first_order' => self::bool() + ['description' => 'Only for a customer\'s first order.'],
            'conditions' => ['type' => 'array', 'items' => self::str(), 'description' => 'Keys of plugins\' conditions that must all hold.'],
            'min_subtotal_minor' => self::int(true) + ['minimum' => 1, 'description' => 'The least the order comes to, without delivery.'],
            'starts_at' => self::str(true) + ['format' => 'date-time', 'description' => 'From when, with its offset; null for right away.'],
            'ends_at' => self::str(true) + ['format' => 'date-time', 'description' => 'The first moment it no longer counts.'],
            'max_uses' => self::int(true) + ['minimum' => 1, 'description' => 'By everybody together; null for no limit.'],
            'max_per_customer' => self::int(true) + ['minimum' => 1, 'description' => 'By each customer; null for no limit.'],
            'paused' => self::bool() + ['description' => 'True to stop it for now; nobody gets it until it is false again.'],
        ];
        $unit = self::object(['code' => self::str(), 'name' => $text, 'decimals' => self::int()], ['code', 'name', 'decimals']);
        $media = ['type' => 'array', 'items' => self::object(['id' => self::int(), 'alt' => $text + ['nullable' => true]], ['id', 'alt'])];
        $listingFields = [
            'name' => $textIn('Its own name; the item\'s without one.'),
            'description' => $textIn('What it is, for customers; the item\'s without one.'),
            'price_minor' => $price('For one of the item\'s unit; the item\'s sale price when left out.'),
            'tax_code' => self::str() + ['maxLength' => 40, 'description' => 'How it is taxed; the item\'s when left out.'],
            'sell_by' => self::str() + ['enum' => ['unit', 'weight'], 'description' => 'unit: whole ones. weight: any part the item\'s unit allows.'],
            'min_quantity' => self::str(true) + ['description' => 'The least someone buys, such as "0.250".'],
            'max_quantity' => self::str(true) + ['description' => 'The most someone buys at once.'],
            'when_out' => self::str() + ['enum' => ['ask', 'similar', 'refund'], 'description' => 'If it runs out after it was ordered: ask the customer, give something similar, or refund it.'],
            'pricing_key' => self::str(true) + ['description' => 'Another way to price it, from a plugin (see the settings); null for price times quantity.'],
            'category_id' => self::int(true) + ['description' => 'Its section of the menu.'],
            'addon_group_ids' => ['type' => 'array', 'items' => self::int(), 'description' => 'The add-ons it offers, in order; replaces the list.'],
            'fields' => ['type' => 'object', 'description' => 'The workspace\'s own fields, by key.'],
        ];
        $groupOut = [
            'id' => self::int(), 'name' => $text, 'min_choices' => self::int(), 'max_choices' => self::int(true),
        ];
        $publicGroup = self::object($groupOut + ['choices' => ['type' => 'array', 'items' => self::object($choice, array_keys($choice))]], [...array_keys($groupOut), 'choices']);
        $hoursNow = self::object([
            'time_zone' => self::str(),
            'weekly' => $weekly,
            'dates' => ['type' => 'array', 'items' => self::object([
                'date' => self::str() + ['format' => 'date'], 'times' => ['type' => 'array', 'items' => $time], 'note' => $text + ['nullable' => true],
            ], ['date', 'times', 'note'])],
            'is_set' => self::bool() + ['description' => 'False when there are no hours, which means always open.'],
            'open_now' => self::bool(),
            'closes_at' => self::str(true) + ['format' => 'date-time', 'description' => 'When it is open and has hours.'],
            'opens_at' => self::str(true) + ['format' => 'date-time', 'description' => 'When it is closed and opens again within 60 days.'],
        ], ['time_zone', 'weekly', 'dates', 'is_set', 'open_now', 'closes_at', 'opens_at']);
        $step = self::object(['to' => self::str(), 'label' => $text, 'needs_reason' => self::bool()], ['to', 'label', 'needs_reason']);
        $listing = [
            'id' => self::int(), 'item_id' => self::int(), 'item_name' => $text, 'variant_id' => self::int(true), 'name' => $text, 'has_own_name' => self::bool(),
            'description' => $text + ['nullable' => true], 'has_own_description' => self::bool(), 'price_minor' => $price('For one of the unit.'), 'currency' => self::str(),
            'tax_code' => self::str(), 'status' => self::str() + ['description' => 'draft, live, sold_out, hidden, or a plugin\'s state.'],
            'sell_by' => $listingFields['sell_by'], 'unit' => $unit, 'min_quantity' => self::str(true), 'max_quantity' => self::str(true),
            'when_out' => $listingFields['when_out'], 'pricing_key' => self::str(true), 'category_id' => self::int(true), 'position' => self::int(),
            'variants' => $variants, 'default_variant_id' => self::int(), 'addon_groups' => self::listOf('CatalogueAddonGroup'), 'media' => $media,
            'sellable' => self::bool() + ['description' => 'False when its item is archived or its pricing plugin is off; the menu then leaves it out.'],
            'on_hand' => self::str(true) + ['description' => 'In stock now, for something kept in stock.'],
            'fields' => ['type' => 'object'], 'published_at' => self::str(true), 'created_at' => self::str(), 'updated_at' => self::str(),
        ];
        $onMenu = array_intersect_key($listing, array_flip(['id', 'name', 'description', 'price_minor', 'currency', 'sell_by', 'unit', 'min_quantity', 'max_quantity', 'variants', 'media'])) + [
            'priced_by_rule' => self::bool() + ['description' => 'The price is where it starts; what is asked for decides the rest.'],
            'addon_groups' => ['type' => 'array', 'items' => $publicGroup],
            'sold_out' => self::bool(),
            'hours' => ['nullable' => true, 'allOf' => [$hoursNow], 'description' => 'Only when it is sold at certain times.'],
        ];
        $sectionOut = ['id' => self::int(), 'name' => $text, 'position' => self::int(), 'listing_count' => self::int()];

        return [
            'CatalogueListing' => self::object($listing + ['steps' => ['type' => 'array', 'items' => $step, 'description' => 'What you may do with its state now; only on one listing.']], array_keys($listing)),
            'CatalogueListingRequest' => self::object([
                'item_id' => self::int(true) + ['description' => 'An inventory item. Left out: one is made with this name and price.'],
                'variant_id' => self::int(true) + ['description' => 'Sell only this variant; left out, the customer picks.'],
                'currency' => self::str() + ['description' => 'A three-letter code; the item\'s or the workspace\'s by default. It never changes later.'],
                'unit' => self::str() + ['description' => 'The new item\'s unit code, such as kg; pc by default.'],
            ] + $listingFields, []),
            'CatalogueListingUpdateRequest' => self::object($listingFields + ['position' => self::int() + ['minimum' => 0, 'description' => 'Its place in its section, from 0.']], []),
            'CatalogueListingStepRequest' => self::object(['to' => self::str() + ['description' => 'live, sold_out or hidden, or a plugin\'s state.'], 'reason' => self::str() + ['maxLength' => 500, 'description' => 'Why, kept in its history; some steps need one.']], ['to']),
            'CatalogueListingChange' => self::object([
                'id' => self::int(), 'from' => self::str(), 'to' => self::str(), 'to_label' => $text + ['nullable' => true], 'by' => self::str() + ['enum' => ['person', 'customer', 'system']],
                'profile_id' => self::int(true), 'person' => self::str(true), 'agent_id' => self::int(true), 'reason' => self::str(), 'at' => self::str() + ['description' => 'UTC.'],
            ], ['id', 'from', 'to', 'to_label', 'by', 'profile_id', 'person', 'agent_id', 'reason', 'at']),
            'CataloguePhotoUpdateRequest' => self::object(['alt' => $textIn('What it shows, for people who can\'t see it.'), 'position' => self::int() + ['minimum' => 0, 'description' => 'From 0, which is the one the menu shows.']], []),
            'CatalogueSection' => self::object($sectionOut, array_keys($sectionOut)),
            'CatalogueSectionRequest' => self::object(['name' => $textIn('Such as Breakfast.')], ['name']),
            'CatalogueSectionUpdateRequest' => self::object(['name' => $textIn('Such as Breakfast.'), 'position' => self::int() + ['minimum' => 0, 'description' => 'Its place on the menu, from 0.']], []),
            'CatalogueAddonGroup' => self::object($groupOut + [
                'currency' => self::str(),
                'choices' => ['type' => 'array', 'items' => self::object($choice + $choiceStock + ['variant_unit' => self::str(true)], [...array_keys($choice + $choiceStock), 'variant_unit'])],
                'used_by' => self::int() + ['description' => 'How many listings offer it.'],
            ], [...array_keys($groupOut), 'currency', 'choices', 'used_by']),
            'CatalogueAddonGroupRequest' => self::object($groupFields, ['name', 'choices']),
            'CatalogueAddonGroupUpdateRequest' => self::object($groupFields, []),
            'CataloguePromotion' => self::object([
                'id' => self::int(),
                'kind' => self::str() + ['enum' => ['code', 'automatic', 'free_delivery']],
                'state' => self::str() + ['enum' => ['running', 'scheduled', 'paused', 'used_up', 'ended']],
                'currency' => self::str(),
                'used_count' => self::int(),
                'discounted_minor' => self::int() + ['description' => 'What it took off so far.'],
                'created_at' => self::str(),
                'updated_at' => self::str(),
                'name' => $text,
            ] + $promotionFields, ['id', 'kind', 'state', 'currency', 'used_count', 'discounted_minor', 'created_at', 'updated_at', 'name', ...array_keys($promotionFields)]),
            'CataloguePromotionRequest' => self::object([
                'kind' => self::str() + ['enum' => ['code', 'automatic', 'free_delivery'], 'description' => 'code: people type it. automatic: everybody gets it. free_delivery: with a code or without.'],
                'name' => $textIn('What you call it, such as Welcome.'),
            ] + $promotionFields, ['kind', 'name']),
            'CataloguePromotionUpdateRequest' => self::object(['name' => $textIn('What you call it.')] + $promotionFields, []),
            'IssuedCoupon' => self::object([
                'id' => self::int() + ['description' => 'The coupon\'s id as a promotion.'],
                'code' => self::str() + ['description' => 'What the customer types; they see it in their area.'],
                'profile' => self::object(['id' => self::int(), 'name' => self::str()], ['id', 'name']),
                'source_type' => self::str() + ['description' => 'What earned it, such as referrals.attribution.'],
                'source_id' => self::int(),
                'names' => $text,
                'percent_bp' => self::int(true) + ['description' => 'Hundredths of a percent: 1000 is 10%.'],
                'amount_minor' => self::int(true) + ['description' => 'In `currency`\'s smallest unit.'],
                'currency' => self::str(),
                'min_subtotal_minor' => self::int(true),
                'expires_at' => self::str(true) + ['description' => 'The first moment it no longer counts; null never ends.'],
                'single_use' => self::bool(),
                'used_count' => self::int(),
                'state' => self::str() + ['enum' => ['live', 'used', 'expired', 'revoked']],
                'issued_at' => self::str(),
                'revoked_at' => self::str(true),
            ], ['id', 'code', 'profile', 'source_type', 'source_id', 'names', 'percent_bp', 'amount_minor', 'currency', 'min_subtotal_minor', 'expires_at', 'single_use', 'used_count', 'state', 'issued_at', 'revoked_at']),
            'CatalogueSettings' => self::object([
                'menu_page_enabled' => self::bool() + ['description' => 'Whether anyone can read the menu at /menu/ and the workspace\'s handle.'],
                'menu_page_url' => self::str(true) + ['description' => 'The address to give customers; null when the workspace has no handle.'],
                'week_start' => self::str() + ['description' => 'The first day of the week here, such as saturday.'],
                'currency' => self::str() + ['description' => 'What new listings and add-ons are priced in.'],
                'pricing_rules' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'label' => $text], ['key', 'label']), 'description' => 'Other ways to price, from plugins.'],
                'states' => ['type' => 'array', 'items' => self::object(['key' => self::str(), 'label' => $text], ['key', 'label']), 'description' => 'The states a listing can be in, those of plugins too.'],
            ], ['menu_page_enabled', 'menu_page_url', 'week_start', 'currency', 'pricing_rules', 'states']),
            'CatalogueSettingsRequest' => self::object(['menu_page_enabled' => self::bool() + ['description' => 'True to let anyone read the menu; false to close the page.']], ['menu_page_enabled']),
            'OpeningHours' => self::object([
                'subject_type' => self::str(),
                'subject_id' => self::int(),
                'own' => $hoursNow,
                'in_force' => $hoursNow,
                'closures' => ['type' => 'array', 'description' => 'The days the shared calendars close here, from yesterday to a year ahead. They are closed in `in_force`, over any hours typed for that day.', 'items' => self::object([
                    'date' => self::str(),
                    'event_id' => self::int() + ['description' => 'The closure in the shared calendar.'],
                    'titles' => $text,
                ], ['date', 'event_id', 'titles'])],
            ], ['subject_type', 'subject_id', 'own', 'in_force']),
            'OpeningHoursRequest' => self::object([
                'weekly' => $weekly + ['description' => 'The hours of an ordinary week, several ranges a day if need be; replaces them.'],
                'dates' => ['type' => 'array', 'description' => 'Days with other hours, such as a holiday; replaces them.', 'items' => self::object([
                    'date' => self::str() + ['format' => 'date'],
                    'times' => ['type' => 'array', 'items' => $time, 'description' => 'Empty: closed all day.'],
                    'note' => $textIn('Why it differs, such as Eid.'),
                ], ['date'])],
            ], []),
            'PublicMenu' => self::object([
                'workspace' => self::object(['name' => self::str(), 'slug' => self::str()], ['name', 'slug']),
                'brand' => ['type' => 'object', 'description' => 'The workspace\'s name, logos, main colour and theme, as on its other public pages.'],
                'hours' => $hoursNow,
                'sections' => ['type' => 'array', 'items' => self::object([
                    'id' => self::int(true), 'name' => $text + ['nullable' => true], 'listings' => ['type' => 'array', 'items' => self::object($onMenu, array_keys($onMenu))],
                ], ['id', 'name', 'listings'])],
            ], ['workspace', 'brand', 'hours', 'sections']),
        ];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array{method: string, path: string, requiredRole: ?string, requiredPermission: ?string, schema: array<string, mixed>}
     */
    private static function route(string $method, string $path, ?string $permission, array $schema): array
    {
        return ['method' => $method, 'path' => $path, 'requiredRole' => null, 'requiredPermission' => $permission, 'schema' => $schema];
    }

    /** @return array<string, mixed> */
    private static function param(string $name, string $type, string $description): array
    {
        return ['name' => $name, 'in' => 'query', 'required' => false, 'description' => $description, 'schema' => ['type' => $type]];
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private static function json(string $description, array $schema): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
    }

    /** @return array<string, mixed> */
    private static function error(string $description): array
    {
        return self::json($description, SchemaBuilder::ref('Error'));
    }

    /** @return array<int, array<string, mixed>> */
    private static function auth(): array
    {
        return [401 => self::error('Missing or invalid authentication'), 403 => self::error('Insufficient permissions')];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function data(array $item): array
    {
        return self::object(['data' => $item], ['data']);
    }

    /** @return array<string, mixed> */
    private static function listOf(string $component): array
    {
        return ['type' => 'array', 'items' => SchemaBuilder::ref($component)];
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required): array
    {
        return ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]);
    }

    /** @return array<string, mixed> */
    private static function int(bool $nullable = false): array
    {
        return ['type' => 'integer'] + ($nullable ? ['nullable' => true] : []);
    }

    /** @return array<string, mixed> */
    private static function str(bool $nullable = false): array
    {
        return ['type' => 'string'] + ($nullable ? ['nullable' => true] : []);
    }

    /** @return array<string, mixed> */
    private static function bool(): array
    {
        return ['type' => 'boolean'];
    }
}
