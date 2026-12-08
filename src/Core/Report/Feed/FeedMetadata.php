<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Report\FeedDataset;

/**
 * `$metadata`: the feed's CSDL, generated from each dataset's declared
 * columns (WHIT-1469, design section 43 §5.1, §5.2, §5.5).
 *
 * CSDL XML, the form every OData v4 client reads (Power BI, Excel and Tableau
 * do not read the JSON form). The DATA is JSON only.
 *
 * - Each column carries `Core.Description` annotations in English and Arabic.
 * - Each entity set carries `Capabilities.FilterRestrictions` listing the
 *   columns that are NOT filterable, so a tool folds only filters the feed
 *   will run; `Capabilities.SortRestrictions` names the two sortable
 *   columns; `$skip`, `$expand` and `$search` are declared unsupported.
 */
final class FeedMetadata
{
    public const NAMESPACE = 'Whity.Feed';

    /** @param list<FeedDataset> $datasets */
    public static function xml(array $datasets): string
    {
        $x = new \XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->startDocument('1.0', 'UTF-8');
        $x->startElementNs('edmx', 'Edmx', 'http://docs.oasis-open.org/odata/ns/edmx');
        $x->writeAttribute('Version', '4.0');

        foreach ([
            ['https://oasis-tcs.github.io/odata-vocabularies/vocabularies/Org.OData.Core.V1.xml', 'Org.OData.Core.V1', 'Core'],
            ['https://oasis-tcs.github.io/odata-vocabularies/vocabularies/Org.OData.Capabilities.V1.xml', 'Org.OData.Capabilities.V1', 'Capabilities'],
        ] as [$uri, $namespace, $alias]) {
            $x->startElementNs('edmx', 'Reference', null);
            $x->writeAttribute('Uri', $uri);
            $x->startElementNs('edmx', 'Include', null);
            $x->writeAttribute('Namespace', $namespace);
            $x->writeAttribute('Alias', $alias);
            $x->endElement();
            $x->endElement();
        }

        $x->startElementNs('edmx', 'DataServices', null);
        $x->startElement('Schema');
        $x->writeAttribute('xmlns', 'http://docs.oasis-open.org/odata/ns/edm');
        $x->writeAttribute('Namespace', self::NAMESPACE);

        foreach ($datasets as $dataset) {
            $x->startElement('EntityType');
            $x->writeAttribute('Name', $dataset->entityType());
            $x->startElement('Key');
            $x->startElement('PropertyRef');
            $x->writeAttribute('Name', $dataset->keyColumn());
            $x->endElement();
            $x->endElement();
            foreach ($dataset->feedColumns() as $column) {
                $x->startElement('Property');
                $x->writeAttribute('Name', $column->name);
                $x->writeAttribute('Type', $column->type);
                $x->writeAttribute('Nullable', $column->nullable ? 'true' : 'false');
                if ($column->type === FeedColumn::DECIMAL) {
                    $x->writeAttribute('Scale', 'variable');
                }
                if ($column->type === FeedColumn::DATETIME) {
                    $x->writeAttribute('Precision', '6');
                }
                self::description($x, $column->labelEn, 'en');
                self::description($x, $column->labelAr, 'ar');
                $x->endElement();
            }
            $x->endElement();
        }

        $x->startElement('EntityContainer');
        $x->writeAttribute('Name', 'Feed');
        foreach ($datasets as $dataset) {
            $x->startElement('EntitySet');
            $x->writeAttribute('Name', $dataset->entitySet());
            $x->writeAttribute('EntityType', self::NAMESPACE . '.' . $dataset->entityType());
            self::description($x, $dataset->label('en'), 'en');
            self::description($x, $dataset->label('ar'), 'ar');
            self::capabilities($x, $dataset);
            $x->endElement();
        }
        $x->endElement();

        $x->endElement(); // Schema
        $x->endElement(); // DataServices
        $x->endElement(); // Edmx
        $x->endDocument();

        return $x->outputMemory();
    }

    private static function description(\XMLWriter $x, string $text, string $language): void
    {
        $x->startElement('Annotation');
        $x->writeAttribute('Term', 'Core.Description');
        // English unqualified, so a tool that reads one description shows it;
        // Arabic under the `ar` qualifier.
        if ($language !== 'en') {
            $x->writeAttribute('Qualifier', $language);
        }
        $x->writeAttribute('String', $text);
        $x->endElement();
    }

    private static function capabilities(\XMLWriter $x, FeedDataset $dataset): void
    {
        $x->startElement('Annotation');
        $x->writeAttribute('Term', 'Capabilities.FilterRestrictions');
        $x->startElement('Record');
        $x->startElement('PropertyValue');
        $x->writeAttribute('Property', 'Filterable');
        $x->writeAttribute('Bool', 'true');
        $x->endElement();
        $x->startElement('PropertyValue');
        $x->writeAttribute('Property', 'NonFilterableProperties');
        $x->startElement('Collection');
        foreach ($dataset->feedColumns() as $column) {
            if (!$column->filterable) {
                $x->writeElement('PropertyPath', $column->name);
            }
        }
        $x->endElement();
        $x->endElement();
        $x->endElement();
        $x->endElement();

        $x->startElement('Annotation');
        $x->writeAttribute('Term', 'Capabilities.SortRestrictions');
        $x->startElement('Record');
        $x->startElement('PropertyValue');
        $x->writeAttribute('Property', 'NonSortableProperties');
        $x->startElement('Collection');
        foreach ($dataset->feedColumns() as $column) {
            if ($column->name !== $dataset->keyColumn() && $column->name !== $dataset->changeColumn()) {
                $x->writeElement('PropertyPath', $column->name);
            }
        }
        $x->endElement();
        $x->endElement();
        $x->endElement();
        $x->endElement();

        foreach (['Capabilities.SkipSupported', 'Capabilities.TopSupported'] as $term) {
            $x->startElement('Annotation');
            $x->writeAttribute('Term', $term);
            $x->writeAttribute('Bool', $term === 'Capabilities.TopSupported' ? 'true' : 'false');
            $x->endElement();
        }

        $x->startElement('Annotation');
        $x->writeAttribute('Term', 'Capabilities.CountRestrictions');
        $x->startElement('Record');
        $x->startElement('PropertyValue');
        $x->writeAttribute('Property', 'Countable');
        $x->writeAttribute('Bool', 'true');
        $x->endElement();
        $x->endElement();
        $x->endElement();

        foreach (['Capabilities.ExpandRestrictions' => 'Expandable', 'Capabilities.SearchRestrictions' => 'Searchable'] as $term => $property) {
            $x->startElement('Annotation');
            $x->writeAttribute('Term', $term);
            $x->startElement('Record');
            $x->startElement('PropertyValue');
            $x->writeAttribute('Property', $property);
            $x->writeAttribute('Bool', 'false');
            $x->endElement();
            $x->endElement();
            $x->endElement();
        }
    }
}
