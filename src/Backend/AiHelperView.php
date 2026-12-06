<?php

declare(strict_types=1);

namespace VHUG\SchemaManagerBundle\Backend;

use Contao\StringUtil;

final class AiHelperView
{
    public function proposalGroups(array $run, array $labels, array $translations): array
    {
        $groups = [];
        $creations = [];
        $homes = [];
        $configuration = !empty($run['configuration']);

        foreach ($run['proposals'] as $index => $proposal) {
            $target = $proposal['target'];
            if ($proposal['status'] === 'pending' && $proposal['action'] === 'create') {
                $creations[$target] = $index;
            }
            if ($proposal['status'] === 'pending' && $proposal['action'] === 'home') {
                $homes[$target.'@'.$proposal['value']] = $index;
            }
            $key = explode('@', $target, 2)[0];
            if (str_starts_with($key, 'translation:')) {
                $key = 'entity:'.($run['inventory']['records'][$key]['pid'] ?? $key);
            }
            $groups[$key][$index] = $proposal;
        }

        $result = [];
        foreach ($groups as $key => $items) {
            $record = $run['inventory']['records'][$key] ?? [];
            $type = match (strstr($key, ':', true)) {
                'author' => $labels['authorGroup'],
                'root' => 'WebSite',
                'archive' => $labels['archiveGroup'],
                'calendar' => $labels['calendarGroup'],
                'event' => 'Event',
                'news' => $record['_mode'] ?? 'Article',
                'page' => ($record['schemaPageType'] ?? '') ?: 'WebPage',
                default => $record['entityType'] ?? 'Thing',
            };
            $title = ($configuration ? $labels['reviewSetting'] : $labels['updateGroup']).' '.$type.' “'.$this->name($key, $run).'”';
            foreach ($items as $item) {
                if ($item['action'] === 'create') {
                    $title = $labels['newGroup'].' '.$item['field'].' “'.$item['value'].'”';
                    break;
                }
            }

            $result[$key] = [
                'title' => $title,
                'pending' => count(array_filter($items, static fn (array $item): bool => $item['status'] === 'pending')),
                'items' => array_map(
                    fn (array $item): array => $this->proposal($item, $run, $labels, $translations, $creations, $homes, $configuration),
                    $items,
                ),
            ];
        }

        return $result;
    }

    public function importFields(array $plan, array $translations): array
    {
        $fields = [];
        foreach ($plan as $key => $group) {
            foreach ($group['variants'] as $language => $variant) {
                foreach ($variant['fields'] + $variant['localized'] as $field => $value) {
                    if (in_array($field, ['registrationIdentifiers', 'registrationNames'], true)) {
                        $value = implode('; ', array_map(
                            static fn (array $row): string => $row['key'].': '.$row['value'],
                            StringUtil::deserialize($value, true),
                        ));
                    } elseif ($field === 'areaServedWorldwide') {
                        $value = $value ? 'Worldwide' : '—';
                    }

                    $fields[$key][$language][] = [
                        'label' => $translations['tl_schema_entity'][$field][0] ?? $translations['tl_schema_translation'][$field][0] ?? $field,
                        'value' => $value,
                    ];
                }
            }
        }

        return $fields;
    }

    private function proposal(array $proposal, array $run, array $labels, array $translations, array $creations, array $homes, bool $configuration): array
    {
        $target = $proposal['target'];
        $field = $proposal['field'];
        $action = $proposal['action'];
        $old = $proposal['old'];
        $value = $proposal['value'];
        $parent = explode('@', $target, 2)[0];
        $dependencies = [];

        if ($action !== 'create' && isset($creations[$parent])) {
            $dependencies[] = $creations[$parent];
        }
        if ($action === 'set' && isset($homes[$target])) {
            $dependencies[] = $homes[$target];
        }
        if ($action === 'add' && isset($creations[$value])) {
            $dependencies[] = $creations[$value];
        }

        $actionLabel = match (true) {
            $action === 'remove' => $labels['removeLinkAction'],
            $configuration => $labels['reviewSetting'],
            $action === 'create' => $labels['createAction'],
            $action === 'home' => $labels['homeAction'],
            $action === 'add' => $labels['linkAction'],
            empty($old) => $labels['fillAction'],
            default => $labels['replaceAction'],
        };

        $help = '';
        if ($action === 'add') {
            $helpTable = match (true) {
                str_starts_with($target, 'news:') => 'tl_news',
                str_starts_with($target, 'page:') => 'tl_page',
                default => 'tl_schema_entity',
            };
            $help = $translations[$helpTable][$field][1] ?? '';
        }

        $localePage = $action === 'home' ? (int) $value : (int) substr(strrchr($target, '@') ?: '', 1);
        $fieldLabel = $this->fieldLabel($proposal, $labels, $translations);
        $isReplacement = ($action === 'set' || ($action !== 'remove' && in_array($field, ['organization', 'schemaPerson'], true)))
            && $old !== '' && $old !== null && $old !== 0;

        return [
            'data' => $proposal,
            'source' => $run['inventory']['sources'][$proposal['source']] ?? [],
            'dependencies' => $dependencies,
            'bulk' => !empty($proposal['bulk']) && !$isReplacement,
            'help' => $help,
            'actionLabel' => $actionLabel,
            'fieldLabel' => $fieldLabel,
            'selectionLabel' => $this->name($target, $run).': '.$actionLabel.' '.$fieldLabel,
            'locale' => $localePage ? strtoupper($run['inventory']['pages'][$localePage]['language'] ?? '') : null,
            'oldDisplay' => $old !== '' && $old !== null ? $this->display($old, $proposal, $run, $labels) : null,
            'valueDisplay' => $this->display($value, $proposal, $run, $labels),
            'options' => match ($field) {
                'schemaMode' => ['' => $labels['coreEventType'], 'enrich' => $labels['enrichEvents'], 'suppress' => $labels['suppressType']],
                'schemaEventStatus' => array_combine(
                    ['', 'EventScheduled', 'EventCancelled', 'EventPostponed', 'EventRescheduled', 'EventMovedOnline'],
                    ['—', 'EventScheduled', 'EventCancelled', 'EventPostponed', 'EventRescheduled', 'EventMovedOnline'],
                ),
                'schemaAttendanceMode' => array_combine(
                    ['', 'OfflineEventAttendanceMode', 'OnlineEventAttendanceMode', 'MixedEventAttendanceMode'],
                    ['—', 'OfflineEventAttendanceMode', 'OnlineEventAttendanceMode', 'MixedEventAttendanceMode'],
                ),
                'schemaType' => ['' => $labels['coreType'], 'Article' => 'Article', 'NewsArticle' => 'NewsArticle', 'BlogPosting' => 'BlogPosting', 'JobPosting' => 'JobPosting', 'suppress' => $labels['suppressType']],
                default => [],
            },
        ];
    }

    private function fieldLabel(array $proposal, array $labels, array $translations): string
    {
        $field = $proposal['field'];
        $target = $proposal['target'];
        if ($proposal['action'] === 'create') {
            return $field;
        }
        if ($proposal['action'] === 'home') {
            return $labels['home'];
        }

        $table = match (true) {
            str_starts_with($target, 'author:') => 'tl_user',
            str_starts_with($target, 'archive:') => 'tl_news_archive',
            str_starts_with($target, 'calendar:') => 'tl_calendar',
            str_starts_with($target, 'event:') => 'tl_calendar_events',
            str_starts_with($target, 'root:') || str_starts_with($target, 'page:') => 'tl_page',
            str_contains($target, '@') || str_starts_with($target, 'translation:') => 'tl_schema_translation',
            str_starts_with($target, 'news:') => 'tl_news',
            default => 'tl_schema_entity',
        };

        return $translations[$table][$field][0] ?? $field;
    }

    private function name(string $key, array $run): string
    {
        $suffix = '';
        if (str_contains($key, '@')) {
            [$key, $page] = explode('@', $key, 2);
            $suffix = ' · '.($run['inventory']['pages'][(int) $page]['title'] ?? $page);
        }
        $record = $run['inventory']['records'][$key] ?? [];
        if (str_starts_with($key, 'translation:')) {
            $parent = $run['inventory']['records']['entity:'.($record['pid'] ?? '')] ?? [];
            $record['name'] = $parent['name'] ?? $key;
        }
        foreach ($run['proposals'] ?? [] as $proposal) {
            if ($proposal['action'] === 'create' && $proposal['target'] === $key) {
                return $proposal['value'].$suffix;
            }
        }

        $title = $record['name'] ?? $record['headline'] ?? $record['title'] ?? $run['inventory']['sources'][$key]['title'] ?? $key;

        return html_entity_decode((string) $title, ENT_QUOTES | ENT_HTML5, 'UTF-8').$suffix;
    }

    private function display(mixed $value, array $proposal, array $run, array $labels): string
    {
        if (in_array($proposal['field'], ['schemaPublisher', 'schemaOrganizer'], true)) {
            return $run['organizations'][(int) $value]['name'] ?? ((int) $value ? '#'.$value : $labels['noPublisher']);
        }
        if ($proposal['field'] === 'schemaMode') {
            return (string) ($value ?: $labels['coreEventType']);
        }
        if ($proposal['field'] === 'schemaType') {
            return (string) ($value ?: $labels['coreType']);
        }
        if ($proposal['action'] === 'home') {
            return (string) ($run['inventory']['pages'][(int) $value]['title'] ?? $value);
        }
        if ($proposal['action'] === 'remove' && $value === $proposal['value']) {
            return $labels['removeLinkAction'].' #'.substr((string) $value, 7);
        }
        if ($proposal['action'] === 'add' && is_string($value) && preg_match('/^(?:entity:|new:)/', $value)) {
            return $this->name($value, $run);
        }
        if (in_array($proposal['action'], ['add', 'remove'], true)) {
            return implode(', ', array_map(
                fn (mixed $id): string => $this->name('entity:'.$id, $run),
                StringUtil::deserialize($value, true),
            ));
        }

        return is_array($value) ? (string) json_encode($value) : (string) ($value ?: '—');
    }
}
