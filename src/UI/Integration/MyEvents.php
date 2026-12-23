<?php

declare(strict_types=1);

namespace srag\Plugins\Opencast\UI\Integration;

use ILIAS\UI\Renderer;
use ILIAS\UI\Component\Table\Data;
use srag\Plugins\Opencast\Container\Container;
use ILIAS\UI\Component\Input\Field\Section;
use ILIAS\UI\Component\Input\Container\Form\Standard;
use ILIAS\Refinery\Transformation;
use srag\Plugins\Opencast\Model\Event\EventAPIRepository;
use srag\Plugins\Opencast\Model\User\xoctUser;
use ILIAS\UI\Implementation\Component\Input\Input;
use ILIAS\UI\Component\Item\Group;
use srag\Plugins\Opencast\Model\Event\Event;
use ILIAS\Data\URI;
use srag\Plugins\Opencast\Model\Series\SeriesAPIRepository;
use ILIAS\UI\Component\Button\Button;
use ILIAS\UI\Component\Table\DataRetrieval;
use ILIAS\Data\Order;
use ILIAS\UI\Component\Table\DataRowBuilder;
use ILIAS\Data\Range;
use Generator;
use ILIAS\Data\Factory;
use ILIAS\UI\Implementation\Component\Symbol\Icon\Icon;

/**
 * @author Fabian Schmid <fabian@sr.solutions>
 * @internal
 */
class MyEvents implements DataRetrieval
{
    use Commons;

    /**
     * Most events loaded at once, e.g. to count them or to filter them by their title
     */
    private const MAX_EVENTS = 1000;

    /**
     * @readonly
     */
    private \ILIAS\Refinery\Factory $refinery;
    /**
     * @readonly
     */
    private EventAPIRepository $event_repository;
    /**
     * @readonly
     */
    private SeriesAPIRepository $series_repository;
    private ?array $event_cache = null;
    /**
     * Events matching the filter for the title, loaded once per request for the count and the rows
     * @var Event[]|null
     */
    private ?array $title_filtered_events = null;
    private string $title_filtered_sort = '';
    private ?URI $target_url = null;
    private string $parameter_name = 'event_id';
    /**
     * @readonly
     */
    private \ilUIFilterService $filter_service;
    private ?array $filter_data = null;
    /**
     * @readonly
     */
    private xoctUser $user;
    private Renderer $ui_renderer;
    private ?URI $calling_url = null;
    private int $default_page_size = 20;

    private array $supported_event_states = [
        Event::STATE_SUCCEEDED,
        Event::STATE_OFFLINE
    ];

    public function __construct(
        private \ILIAS\UI\Factory $ui_factory,
        private Container $container,
        private Events $events
    ) {
        $this->refinery = $this->container->ilias()->refinery();
        $this->event_repository = $this->container->get(EventAPIRepository::class);
        $this->series_repository = $this->container->get(SeriesAPIRepository::class);
        $this->filter_service = $this->container->ilias()->uiService()->filter();
        $this->user = $this->container->get(xoctUser::class);
        $this->ui_renderer = $this->container->ilias()->ui()->renderer();
    }

    protected function getFilter(URI $target_url): \ILIAS\UI\Component\Input\Container\Filter\Standard
    {
        // init series
        $series = [];
        foreach ($this->series_repository->getAllForUser($this->user->getUserRoleName()) as $item) {
            $series[$item->getIdentifier()] = $item->getMetadata()->getField('title')->getValue();
        }
        uasort($series, 'strnatcasecmp');

        $inputs = [
            'textFilter' => $this->ui_factory->input()->field()->text(
                $this->container->translator()->translate('event_title')
            ),
            'series' => $this->ui_factory->input()->field()->select(
                $this->container->translator()->translate('event_series'),
                $series
            )
            //            ,'start' => $this->ui_factory->input()->field()->text(
            //                $this->container->translator()->translate('event_start')
            //            )->withValue((new \DateTime())->format('d.m.Y')),
        ];
        $filter = $this->filter_service->standard(
            self::class,
            (string) $target_url,
            $inputs,
            array_map(static fn(string $key): string => $key, array_keys($inputs)),
            true,
            true
        );

        $this->filter_data = $this->filter_service->getData($filter);
        return $filter;
    }

    public function asItemGroupWithFilters(
        URI $calling_url,
        URI $target_url,
        string $parameter_name = 'event_id'
    ): array {
        $filter = $this->getFilter($calling_url);

        return [
            $filter,
            $this->asItemGroup($target_url, $parameter_name)
        ];
    }

    public function asItemGroup(
        URI $target_url,
        string $parameter_name = 'event_id'
    ): Group {
        $items = [];

        /** @var Event $event */
        foreach ($this->getEvents() as $event) {
            $action = (string) $target_url->withParameter(
                $parameter_name,
                $event->getIdentifier()
            );

            $actions = [
                $this->ui_factory->button()->shy(
                    $this->translate("select"),
                    $action
                ),
            ];
            $items[] = $this->events->asItem(
                $event,
                $this->ui_factory->button()->standard(
                    $t("select"),
                    $action
                ),
                $actions
            );
        }

        return $this->ui_factory->item()->group(
            $this->translate("config_events"),
            $items
        );
    }

    public function asForm(URI $post_url, ?Transformation $transformation = null): Standard
    {
        return $this->ui_factory->input()->container()->form()->standard(
            (string) $post_url,
            [
                $this->asFormSection($transformation)
            ]
        );
    }

    public function asFormSection(?Transformation $transformation = null): Section
    {
        return $this->ui_factory->input()->field()->section(
            [
                $this->asInput($transformation)
            ],
            $this->container->translator()->translate("config_events"),
        );
    }

    public function asDataTableWithFilters(
        URI $calling_url,
        URI $target_url,
        string $parameter_name = 'event_id',
        ?int $default_page_size = null
    ): array {
        $filter = $this->getFilter($calling_url);

        return [
            $filter,
            $this->asDataTable($calling_url, $target_url, $parameter_name, $default_page_size)
        ];
    }

    public function asDataTable(
        URI $calling_url,
        URI $target_url,
        string $parameter_name = 'event_id',
        ?int $default_page_size = null
    ): Data {
        $this->default_page_size = $default_page_size ?? $this->default_page_size;
        $this->calling_url = $calling_url;
        $this->target_url = $target_url;
        $this->parameter_name = $parameter_name;

        $factory = new Factory();
        $date_format = $factory->dateFormat()->withTime24($factory->dateFormat()->standard());

        return $this
            ->ui_factory
            ->table()
            ->data(
                $this->container->translator()->translate("config_events"),
                [
                    'preview' => $this
                        ->ui_factory
                        ->table()
                        ->column()
                        ->statusIcon(
                            $this->container->translator()->translate("event_preview")
                        )
                        ->withIsSortable(false),
                    'title' => $this
                        ->ui_factory
                        ->table()
                        ->column()
                        ->text(
                            $this->container->translator()->translate("event_title")
                        ),
                    'date' => $this
                        ->ui_factory
                        ->table()
                        ->column()
                        ->date(
                            $this->container->translator()->translate("event_date"),
                            $date_format
                        ),
                    'series' => $this
                        ->ui_factory
                        ->table()
                        ->column()
                        ->text(
                            $this->container->translator()->translate("event_series")
                        ),
                    'presenter' => $this
                        ->ui_factory
                        ->table()
                        ->column()
                        ->text(
                            $this->container->translator()->translate("event_presenter")
                        )
                        ->withIsOptional(false), // could be optional in the future
                    /*'status' => $this->ui_factory->table()->column()->text(
                        $this->container->translator()->translate("event_processing_state")
                    )->withIsOptional(true),*/
                    'action' => $this
                        ->ui_factory
                        ->table()
                        ->column()
                        ->text(
                            $this->container->translator()->translate("select")
                        )
                        ->withIsSortable(false),
                ],
                $this
            )
            ->withRequest($this->container->ilias()->http()->request())
            ->withRange(new Range(0, $this->default_page_size));
    }

    public function getRows(
        DataRowBuilder $row_builder,
        array $visible_column_ids,
        Range $range,
        Order $order,
        ?array $filter_data,
        ?array $additional_parameters
    ): Generator {
        $sorting = $order->get();

        foreach (
            $this->getEvents(
                $range->getStart(),
                $range->getLength(),
                key($sorting),
                current($sorting)
            ) as $event
        ) {
            $action = (string) $this->target_url->withParameter($this->parameter_name, $event->getIdentifier());

            $processing_state = $event->getProcessingState();
            $is_successfully_processed = in_array($processing_state, $this->supported_event_states, true);

            $thumbnail = $this->ui_factory->symbol()->icon()->custom(
                $event->publications()->getThumbnailUrl(),
                $event->getTitle(),
                Icon::LARGE
            );

            // Thumbsnails are only linked if the event is successfully processed
            if ($is_successfully_processed) {
                $thumbnail = $thumbnail->withAdditionalOnLoadCode(
                    fn(string $id): string => "let img_link = document.getElementById('$id'); 
                    img_link.onclick = function() { window.location.href = '$action';};
                    img_link.style.cursor = 'pointer';
                    "
                );
            }

            // we have to resize the thumbnail to a fixed width of 220px
            $thumbnail = $thumbnail->withAdditionalOnLoadCode(
                fn(string $id): string => "
                        let img = document.getElementById('$id');
                        img.style.width = '220px';
                        img.style.height = 'auto';"
            );

            $select_action = $this->ui_factory->link()->standard(
                $this->container->translator()->translate("select"),
                $action
            );

            yield $row_builder->buildDataRow(
                $event->getIdentifier(),
                [
                    'preview' => $thumbnail,
                    'title' => $event->getTitle(),
                    'date' => $event->getStart(),
                    'series' => $this->getSeriesName($event),
                    'presenter' => implode(", ", $event->getPresenter()),
                    'status' => $processing_state,
                    'action' => $is_successfully_processed ? $this->ui_renderer->render($select_action) : ''
                ]
            );
        }
    }

    public function getTotalRowCount(?array $filter_data, ?array $additional_parameters): ?int
    {
        return count($this->getEvents());
    }

    public function asModal(
        Button $triggerer,
        URI $target_url,
        string $parameter_name = 'event_id'
    ): array {
        $round_trip = $this->ui_factory->modal()->roundtrip(
            $this->container->translator()->translate("publication_usage_md_type_select"),
            [
                $this->asItemGroup($target_url, $parameter_name)
            ],
            [],
            (string) $target_url,
        );

        $triggerer = $triggerer->withOnClick($round_trip->getShowSignal());

        return [$triggerer, $round_trip];
    }

    public function asInput(?Transformation $transformation = null): Input
    {
        $events = $this->getEvents();

        $options = [];
        foreach ($events as $event) {
            $identifier = $event->getIdentifier();

            $options[$identifier] = sprintf(
                '%s: %s - %s',
                $this->getSeriesName($event),
                $event->getTitle(),
                substr($identifier, 0, 5),
            );
        }
        // sort by title
        asort($options);

        return $this->ui_factory->input()->field()->select(
            $this->container->translator()->translate("publication_usage_md_type_select"),
            $options
        )->withAdditionalTransformation($this->buildTrafo($transformation))->withRequired(true);
    }

    private function buildTrafo(?Transformation $transformation = null): Transformation
    {
        if ($transformation !== null) {
            return $transformation;
        }

        return $this->refinery->custom()->transformation(fn($value) => $value);
    }

    /**
     * @return Event[]
     */
    private function getEvents(
        int $offset = 0,
        int $limit = self::MAX_EVENTS,
        string $sort = 'title',
        string $order = 'ASC'
    ): array {
        if ($this->event_cache !== null) {
            return $this->event_cache;
        }

        // the api doesn't deliver a max count, so we fetch (limit + 1) to see if there should be a 'next' page
        try {
            $xoct_user = xoctUser::getInstance($this->container->ilias()->user());
            $identifier = $xoct_user->getIdentifier();
            if ($identifier === '') {
                return [];
            }

            $filter = $this->filter_data ?? [];
            $filter = array_filter($filter, static fn($value): bool => $value !== '');
            $filter['status'] = 'EVENTS.EVENTS.STATUS.PROCESSED';

            // The filter input is keyed 'series' because that is what the stored filter state
            // uses; the API knows a series only as 'is_part_of'.
            if (isset($filter['series'])) {
                $filter['is_part_of'] = $filter['series'];
                unset($filter['series']);
            }

            // The event list "series" column is sorted by the series name.
            // Opencast supports this natively through the `series_name` sort
            // criterion, so we let the API sort the full result set server-side
            // and paginate correctly across all pages.
            if ($sort === 'series') {
                $sort = 'series_name';
            }

            // The filter for the title is sent as 'textFilter', which Opencast applies to all fields
            // (series, presenters, ...). Its 'title' filter only matches whole titles. So the events are
            // narrowed by 'textFilter' and then filtered by their title here, which also means the
            // pagination has to happen here, see OpencastPageComponent#59. The table asks for the count
            // first and then for the rows (maybe in another order), so the events are only loaded once.
            $title_filter = $filter['textFilter'] ?? null;
            if (is_string($title_filter) && $title_filter !== '') {
                if ($this->title_filtered_events === null) {
                    $events = $this->event_repository->getFiltered(
                        $filter,
                        '',
                        [$xoct_user->getUserRoleName()],
                        0,
                        self::MAX_EVENTS,
                        "$sort:$order",
                        true
                    );
                    $this->title_filtered_events = array_values(array_filter(
                        $events,
                        static fn(Event $event): bool => mb_stripos($event->getTitle(), $title_filter) !== false
                    ));
                    $this->title_filtered_sort = "$sort:$order";
                } elseif ($this->title_filtered_sort !== "$sort:$order") {
                    $this->title_filtered_events = $this->sortEvents($this->title_filtered_events, $sort, $order);
                    $this->title_filtered_sort = "$sort:$order";
                }

                return array_slice($this->title_filtered_events, $offset, $limit);
            }

            $events = $this->event_repository->getFiltered(
                $filter,
                '',
                [$xoct_user->getUserRoleName()],
                $offset,
                $limit,
                "$sort:$order",
                true
            );
        } catch (\Throwable) {
            return [];
        }
        // we cannot filter by processing state here, as the api does not deliver this information directly ant this
        // would lead to non mathcing amount of rows. e.g. if 5 events should be displayed, but only 3 are processed,
        // only 3 would be displayed. pagination would not work correctly then.

        /*return array_filter($events, static function (Event $event): bool {
            return $event->getProcessingState() === Event::STATE_SUCCEEDED;
        });*/

        return $events;
    }

    /**
     * Sorts already loaded events like Opencast does for the sortable columns of the table.
     *
     * @param Event[] $events
     * @return Event[]
     */
    private function sortEvents(array $events, string $sort, string $order): array
    {
        $value = match ($sort) {
            'date' => static fn(Event $event): string => $event->getStart()->format('Y-m-d H:i:s'),
            'series_name' => fn(Event $event): string => mb_strtolower($this->getSeriesName($event)),
            'presenter' => static fn(Event $event): string => mb_strtolower(implode(', ', $event->getPresenter())),
            default => static fn(Event $event): string => mb_strtolower($event->getTitle()),
        };
        usort($events, static fn(Event $a, Event $b): int => strcmp($value($a), $value($b)));

        return strtoupper($order) === 'DESC' ? array_reverse($events) : $events;
    }
}
