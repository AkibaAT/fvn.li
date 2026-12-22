<?php

declare(strict_types=1);

// Site languages mapped to Meilisearch tokenizer locales.
$dialogueLocales = [
    'ara' => 'ara',
    'bul' => 'bul',
    'ces' => 'ces',
    'cmn' => 'cmn',
    'dan' => 'dan',
    'deu' => 'deu',
    'ell' => 'ell',
    'eng' => 'eng',
    'esm' => 'spa',
    'fas' => 'pes',
    'fil' => 'tgl',
    'fin' => 'fin',
    'fra' => 'fra',
    'heb' => 'heb',
    'hin' => 'hin',
    'hun' => 'hun',
    'ind' => 'ind',
    'ita' => 'ita',
    'jpn' => 'jpn',
    'kor' => 'kor',
    'lit' => 'lit',
    'nld' => 'nld',
    'nor' => 'nob',
    'pob' => 'por',
    'pol' => 'pol',
    'por' => 'por',
    'ron' => 'ron',
    'rus' => 'rus',
    'slk' => 'slk',
    'spa' => 'spa',
    'swe' => 'swe',
    'tha' => 'tha',
    'tur' => 'tur',
    'ukr' => 'ukr',
    'vie' => 'vie',
    'yue' => 'cmn',
    'zho' => 'zho',
];

return [

    /*
    |--------------------------------------------------------------------------
    | Default Search Engine
    |--------------------------------------------------------------------------
    |
    | This option controls the default search connection that gets used while
    | using Laravel Scout. This connection is used when syncing all models
    | to the search service. You should adjust this based on your needs.
    |
    | Supported: "algolia", "meilisearch", "typesense",
    |            "database", "collection", "null"
    |
    */

    'driver' => env('SCOUT_DRIVER', 'meilisearch'),

    /*
    |--------------------------------------------------------------------------
    | Index Prefix
    |--------------------------------------------------------------------------
    |
    | Here you may specify a prefix that will be applied to all search index
    | names used by Scout. This prefix may be useful if you have multiple
    | "tenants" or applications sharing the same search infrastructure.
    |
    */

    'prefix' => env('SCOUT_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Queue Data Syncing
    |--------------------------------------------------------------------------
    |
    | This option allows you to control if the operations that sync your data
    | with your search engines are queued. When this is set to "true" then
    | all automatic data syncing will get queued for better performance.
    |
    */

    'queue' => env('SCOUT_QUEUE', false),

    /*
    |--------------------------------------------------------------------------
    | Database Transactions
    |--------------------------------------------------------------------------
    |
    | This configuration option determines if your data will only be synced
    | with your search indexes after every open database transaction has
    | been committed, thus preventing any discarded data from syncing.
    |
    */

    'after_commit' => true,

    /*
    |--------------------------------------------------------------------------
    | Chunk Sizes
    |--------------------------------------------------------------------------
    |
    | These options allow you to control the maximum chunk size when you are
    | mass importing data into the search engine. This allows you to fine
    | tune each of these chunk sizes based on the power of the servers.
    |
    */

    'chunk' => [
        'searchable' => 5000,
        'unsearchable' => 5000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Soft Deletes
    |--------------------------------------------------------------------------
    |
    | This option allows to control whether to keep soft deleted records in
    | the search indexes. Maintaining soft deleted records can be useful
    | if your application still needs to search for the records later.
    |
    */

    'soft_delete' => false,

    /*
    |--------------------------------------------------------------------------
    | Identify User
    |--------------------------------------------------------------------------
    |
    | This option allows you to control whether to notify the search engine
    | of the user performing the search. This is sometimes useful if the
    | engine supports any analytics based on this application's users.
    |
    | Supported engines: "algolia"
    |
    */

    'identify' => env('SCOUT_IDENTIFY', false),

    /*
    |--------------------------------------------------------------------------
    | Algolia Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Algolia settings. Algolia is a cloud hosted
    | search engine which works great with Scout out of the box. Just plug
    | in your application ID and admin API key to get started searching.
    |
    */

    'algolia' => [
        'id' => env('ALGOLIA_APP_ID', ''),
        'secret' => env('ALGOLIA_SECRET', ''),
        'index-settings' => [
            // 'users' => [
            //     'searchableAttributes' => ['id', 'name', 'email'],
            //     'attributesForFaceting'=> ['filterOnly(email)'],
            // ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Meilisearch Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Meilisearch settings. Meilisearch is an open
    | source search engine with minimal configuration. Below, you can state
    | the host and key information for your own Meilisearch installation.
    |
    | See: https://www.meilisearch.com/docs/learn/configuration/instance_options#all-instance-options
    |
    */

    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST', 'http://localhost:7700'),
        'key' => env('MEILISEARCH_KEY'),

        /*
         * Embedders, applied through the dedicated embedders endpoint by
         * meilisearch:embedders rather than alongside index-settings below.
         * Meilisearch resolves one settings payload as a single task, so an
         * embedder it cannot build fails the whole payload and leaves the index
         * with no filterable or sortable attributes at all.
         *
         * The huggingFace source only accepts models whose declared
         * architecture is BertModel or ModernBert.
         */
        'index-embedders' => [
            'games' => [
                'default' => [
                    'source' => 'huggingFace',
                    'model' => env('MEILISEARCH_EMBEDDER_MODEL', 'BAAI/bge-base-en-v1.5'),

                    /*
                     * Carries only the fields that distinguish one game from
                     * another, since surplus text dilutes them: the title, the
                     * author, the tags, and the opening of the synopsis. The
                     * synopsis lives in full_description; description is usually
                     * a one-line tagline, so it stands in only where the synopsis
                     * is missing. Tags need an explicit join, as an array renders
                     * as one run-on word, and the guards keep a game missing a
                     * field from rendering stray punctuation.
                     */
                    'documentTemplate' => 'A visual novel called {{doc.name}}{% if doc.authors %} by {{doc.authors}}{% endif %}.{% if doc.tags %} Tags: {{doc.tags | join: ", "}}.{% endif %} {{doc.full_description | default: doc.description | truncatewords: 40}}',

                    // Comfortably above what the template renders for the longest
                    // game, so the word limit above is the only thing that
                    // shortens a prompt and no prompt is cut mid-word.
                    'documentTemplateMaxBytes' => 1000,
                ],
            ],
        ],

        'dialogue-locales' => $dialogueLocales,

        'index-settings' => [
            'game_dialogue_texts' => [
                'filterableAttributes' => [
                    [
                        'attributePatterns' => [
                            'game_id',
                            'language',
                            'version_ids',
                            'character_ids',
                        ],
                        'features' => [
                            'facetSearch' => false,
                            'filter' => [
                                'equality' => true,
                                'comparison' => false,
                            ],
                        ],
                    ],
                ],
                'sortableAttributes' => [],
                'searchableAttributes' => [
                    'text_content',
                ],
                'localizedAttributes' => array_map(
                    fn (string $language, string $locale): array => [
                        'attributePatterns' => ["text_content.{$language}"],
                        'locales' => [$locale],
                    ],
                    array_keys($dialogueLocales),
                    $dialogueLocales
                ),
                'displayedAttributes' => [
                    'id',
                    'text_id',
                    'game_id',
                    'text_content',
                    'language',
                    'version_ids',
                    'character_ids',
                    'first_seen_version_id',
                ],
                'facetSearch' => false,
                'typoTolerance' => [
                    'enabled' => true,
                    'minWordSizeForTypos' => [
                        'oneTypo' => 4,
                        'twoTypos' => 8,
                    ],
                ],
            ],
            'games' => [
                'filterableAttributes' => [
                    // Identifiers
                    'id',

                    // Status and visibility
                    'status',
                    'is_visible',
                    'is_delisted',

                    // Content flags
                    'is_nsfw',

                    // Pricing and availability
                    'is_paid',
                    'has_demo',
                    'min_price',
                    'is_on_sale',
                    'sale_discount_percent',

                    // Technical details
                    'game_engine',
                    'supported_languages',

                    // Platform support (where game runs)
                    'is_windows',
                    'is_linux',
                    'is_mac',
                    'is_android',
                    'is_web',

                    // Store platform (where game is hosted)
                    'platform',

                    // Ratings and popularity
                    'rating_score',
                    'rating_count',

                    // Word count (for reading time filter)
                    'english_word_count',
                    'primary_word_count',
                    'source_language_id',

                    // Tags and categorization
                    'tags',
                    'game_jams',

                    // Dates
                    'created_at',
                    'initially_published_at',
                    'latest_version_published_at',
                    'first_visible_at',

                    // Custom features
                    'has_custom_page',
                    'custom_page_updated_at',
                ],
                'sortableAttributes' => [
                    'name',
                    'rating_score',
                    'rating_count',
                    'min_price',
                    'created_at',
                    'initially_published_at',
                    'latest_version_published_at',
                    'first_visible_at',
                    'custom_page_updated_at',
                    'english_word_count',
                    'primary_word_count',
                    'trending_score',
                ],
                'searchableAttributes' => [
                    'name',
                    'authors',
                    'custom_tags',
                    'tags',
                ],
                /*
                 * Put `sort` ahead of relevance rules so explicit user sorts
                 * (e.g. Highest Rated, Latest Update, Name) actually order
                 * search results by the chosen field. When `sort=relevance`,
                 * no `sort` parameter is sent to Meilisearch, so this rule is
                 * a no-op and default relevance ranking applies unchanged.
                 */
                'rankingRules' => [
                    'sort',
                    'words',
                    'typo',
                    'proximity',
                    'attributeRank',
                    'wordPosition',
                    'exactness',
                ],
                'displayedAttributes' => [
                    'id',
                    'name',
                    'slug',
                    'authors',
                    'description',
                    'full_description',
                    'custom_description',
                    'custom_tags',
                    'status',
                    'is_visible',
                    'is_delisted',
                    'is_nsfw',
                    'is_paid',
                    'has_demo',
                    'min_price',
                    'is_on_sale',
                    'sale_discount_percent',
                    'game_engine',
                    'supported_languages',
                    'is_windows',
                    'is_linux',
                    'is_mac',
                    'is_android',
                    'is_web',
                    'tags',
                    'rating_score',
                    'rating_count',
                    'english_word_count',
                    'primary_word_count',
                    'source_language_id',
                    'trending_score',
                    'created_at',
                    'initially_published_at',
                    'latest_version_published_at',
                    'first_visible_at',
                    'has_custom_page',
                    'custom_page_updated_at',
                ],
                'typoTolerance' => [
                    'enabled' => true,
                    'minWordSizeForTypos' => [
                        'oneTypo' => 3,
                        'twoTypos' => 6,
                    ],
                ],
                'pagination' => [
                    'maxTotalHits' => 10000,
                ],
            ],
            'tags' => [
                'filterableAttributes' => [
                    'game_count',
                    'created_at',
                    'updated_at',
                ],
                'sortableAttributes' => [
                    'name',
                    'game_count',
                    'created_at',
                    'updated_at',
                ],
                'searchableAttributes' => [
                    'name',
                ],
                'displayedAttributes' => [
                    'id',
                    'name',
                    'slug',
                    'game_count',
                    'created_at',
                    'updated_at',
                ],
                'typoTolerance' => [
                    'enabled' => true,
                    'minWordSizeForTypos' => [
                        'oneTypo' => 3,
                        'twoTypos' => 6,
                    ],
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Typesense Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your Typesense settings. Typesense is an open
    | source search engine using minimal configuration. Below, you will
    | state the host, key, and schema configuration for the instance.
    |
    */

    'typesense' => [
        'client-settings' => [
            'api_key' => env('TYPESENSE_API_KEY', 'xyz'),
            'nodes' => [
                [
                    'host' => env('TYPESENSE_HOST', 'localhost'),
                    'port' => env('TYPESENSE_PORT', '8108'),
                    'path' => env('TYPESENSE_PATH', ''),
                    'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
                ],
            ],
            'nearest_node' => [
                'host' => env('TYPESENSE_HOST', 'localhost'),
                'port' => env('TYPESENSE_PORT', '8108'),
                'path' => env('TYPESENSE_PATH', ''),
                'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
            ],
            'connection_timeout_seconds' => env('TYPESENSE_CONNECTION_TIMEOUT_SECONDS', 2),
            'healthcheck_interval_seconds' => env('TYPESENSE_HEALTHCHECK_INTERVAL_SECONDS', 30),
            'num_retries' => env('TYPESENSE_NUM_RETRIES', 3),
            'retry_interval_seconds' => env('TYPESENSE_RETRY_INTERVAL_SECONDS', 1),
        ],
        // 'max_total_results' => env('TYPESENSE_MAX_TOTAL_RESULTS', 1000),
        'model-settings' => [
            // User::class => [
            //     'collection-schema' => [
            //         'fields' => [
            //             [
            //                 'name' => 'id',
            //                 'type' => 'string',
            //             ],
            //             [
            //                 'name' => 'name',
            //                 'type' => 'string',
            //             ],
            //             [
            //                 'name' => 'created_at',
            //                 'type' => 'int64',
            //             ],
            //         ],
            //         'default_sorting_field' => 'created_at',
            //     ],
            //     'search-parameters' => [
            //         'query_by' => 'name'
            //     ],
            // ],
        ],
    ],

];
