<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

use Whity\Sdk\Feed\Dataset;

/**
 * Row-level datasets a plugin adds to the workspace's data feed (SDK 1.203,
 * WHIT-1554, design section 43 §4.4, register DF.4).
 *
 * ```php
 * public function getFeedDatasets(): array
 * {
 *     return [new RewardsDataset($this->pdo)];
 * }
 * ```
 *
 * Each {@see Dataset} becomes an OData entity set named under the plugin's
 * namespace ({@see \Whity\Sdk\PluginNamespace::slug()}), such as
 * `loyalty_plus_Rewards`, with its own paging and its own errors. It is in
 * `$metadata` and the service document for a person who holds its permission,
 * in a workspace where the plugin is on.
 *
 * Checked when the plugin loads: a dataset with a bad name, a field named
 * `id`, `updated_at` or `deleted`, no label in English and Arabic, a
 * permission that is neither the plugin's own nor a core one, or a name
 * another dataset has, is left out with a logged reason, and the plugin keeps
 * loading. Core calls the datasets in web requests only; build them from
 * {@see \Whity\app()} services, and read nothing while loading.
 *
 * Aggregated reports need nothing more: a `WorkspaceReports` report is in the
 * feed already, flattened.
 */
interface FeedDatasets
{
    /** @return list<Dataset> */
    public function getFeedDatasets(): array;
}
