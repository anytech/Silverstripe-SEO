<?php

namespace Anytech\SEO\AIOptimize\Model;

use Symfony\Component\Intl\Countries;
use SilverStripe\Core\Environment;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\NumericField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Forms\TextareaField;
use SilverStripe\Forms\TextField;

/**
 * All AI Optimize configuration. Lives in its own table (not SiteConfig) and is
 * edited under the "AI Optimize" admin. Singleton - exactly one row.
 */
class AISettings extends DataObject {
    private static $table_name = 'AISettings';
    private static $singular_name = 'AI Optimize Settings';
    private static $plural_name = 'AI Optimize Settings';

    private static $db = [
        'EnableAIOptimize' => 'Boolean',
        'AIProvider' => 'Varchar(20)',
        'AIModel' => 'Varchar(100)',
        'AITemperature' => 'Decimal(4,2)',
        'AIMaxTokens' => 'Int',
        'AIRateLimitDelay' => 'Int',
        'AIRequestTimeout' => 'Int',
        'AIRetryAttempts' => 'Int',
        'AIRetryBaseDelay' => 'Int',
        'GSCProperty' => 'Varchar(255)',
        'GSCLastSynced' => 'Datetime',
        'GSCLookbackDays' => 'Int',
        'SnapshotRetentionDays' => 'Int',
        'GSCDataLagDays' => 'Int',
        'GSCMaxQueriesPerPage' => 'Int',
        'GSCGrowthClicksFloor' => 'Int',
        'SearchCountry' => 'Varchar(2)',
        'CompetitorResearch' => 'Boolean',
        'CompetitorCount' => 'Int',
        'CompetitorInstructions' => 'Text',
        // Freshness reuse window + a dedicated (tighter) opportunity band for competitor research.
        'CompetitorMaxAgeDays' => 'Int',
        'CompetitorMinImpressions' => 'Int',
        'CompetitorPositionMin' => 'Int',
        'CompetitorPositionMax' => 'Int',
        'AIMaxSearchUses' => 'Int',
        'AIContextValueLimit' => 'Int',
        'AIAdditionalRules' => 'Text',
        // Migration marker: backfills CompetitorResearch=on for installs that
        // predate the toggle (research always ran before it was configurable).
        'CompetitorDefaultsInitialised' => 'Boolean',
        'AIContext' => 'Text',
        'NegativeKeywords' => 'Text',
        'AIAutoApply' => 'Boolean',
        'AIBatchSize' => 'Int',
        'AIMinImpressions' => 'Int',
        'AIPositionMin' => 'Int',
        'AIPositionMax' => 'Int',
        'AICooldownDays' => 'Int',
        'AIGrowthThreshold' => 'Int',
    ];

    private static $defaults = [
        'CompetitorResearch' => true,
        'CompetitorCount' => 3,
    ];

    private static $cached;

    public static function current(): self {
        if (self::$cached !== null) {
            return self::$cached;
        }
        $settings = self::get()->first();
        if (!$settings) {
            $settings = self::create();
            $settings->write();
        }
        return self::$cached = $settings;
    }

    public static function tableExists(): bool {
        return DB::get_schema()->hasTable('AISettings');
    }

    public static function enabled(): bool {
        return self::tableExists() && self::current()->EnableAIOptimize;
    }

    public function onBeforeWrite(): void {
        parent::onBeforeWrite();
        $this->AIProvider = $this->AIProvider ?: 'gemini';
        $this->AIModel = $this->AIModel ?: 'gemini-2.5-flash-lite';
        $this->AITemperature = $this->AITemperature ?: 0.4;
        $this->AIMaxTokens = $this->AIMaxTokens ?: 8192;
        $this->AIRateLimitDelay = $this->AIRateLimitDelay ?: 2;
        $this->AIRequestTimeout = $this->AIRequestTimeout ?: 60;
        $this->AIRetryAttempts = $this->AIRetryAttempts ?: 4;
        $this->AIRetryBaseDelay = $this->AIRetryBaseDelay ?: 300;
        $this->GSCLookbackDays = $this->GSCLookbackDays ?: 28;
        $this->GSCDataLagDays = $this->GSCDataLagDays ?: 3;
        $this->GSCMaxQueriesPerPage = $this->GSCMaxQueriesPerPage ?: 10;
        $this->GSCGrowthClicksFloor = $this->GSCGrowthClicksFloor ?: 5;
        $this->AIMaxSearchUses = $this->AIMaxSearchUses ?: 3;
        $this->AIContextValueLimit = $this->AIContextValueLimit ?: 16000;
        $this->CompetitorCount = $this->CompetitorCount ?: 3;
        $this->CompetitorMaxAgeDays = $this->CompetitorMaxAgeDays ?: 30;
        $this->CompetitorMinImpressions = $this->CompetitorMinImpressions ?: 50;
        $this->CompetitorPositionMin = $this->CompetitorPositionMin ?: 5;
        $this->CompetitorPositionMax = $this->CompetitorPositionMax ?: 15;
        $this->AIBatchSize = $this->AIBatchSize ?: 10;
        $this->AIMinImpressions = $this->AIMinImpressions ?: 10;
        $this->AIPositionMin = $this->AIPositionMin ?: 5;
        $this->AIPositionMax = $this->AIPositionMax ?: 20;
        $this->AICooldownDays = $this->AICooldownDays ?: 14;
        $this->AIGrowthThreshold = $this->AIGrowthThreshold ?: 10;
    }

    public function getTitle() {
        return 'Settings';
    }

    /**
     * Negative keywords as an array (split on newlines or commas).
     *
     * @return string[]
     */
    public function getNegativeKeywordList(): array {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', (string)$this->NegativeKeywords))));
    }

    /**
     * Display name of the configured competitor search country, or '' for none.
     */
    public function searchCountryName(): string {
        $code = strtoupper((string)$this->SearchCountry);
        return ($code && Countries::exists($code)) ? Countries::getName($code) : '';
    }

    public function getCMSFields(): FieldList {
        return FieldList::create(
            TabSet::create(
                'Root',
                Tab::create(
                    'Connection',
                    'Connection',
                    CheckboxField::create('EnableAIOptimize', 'Enable AI Optimize'),
                    DropdownField::create('AIProvider', 'AI provider', [
                        'gemini' => 'Google Gemini',
                        'openai' => 'OpenAI',
                        'anthropic' => 'Anthropic',
                    ]),
                    TextField::create('AIModel', 'Model')
                        ->setDescription('e.g. gemini-2.5-flash, gpt-4o-mini, claude-haiku-4-5'),
                    ReadonlyField::create('AIApiKeyStatus', 'AI API key')
                        ->setValue($this->apiKeyStatus())
                        ->setDescription('Set via the GEMINI_KEY / OPENAI_KEY / ANTHROPIC_KEY environment variable.'),
                    NumericField::create('AITemperature', 'Temperature')->setScale(2),
                    NumericField::create('AIMaxTokens', 'Max output tokens'),
                    NumericField::create('AIRateLimitDelay', 'Rate-limit delay (seconds between calls)'),
                    NumericField::create('AIRequestTimeout', 'Request timeout (seconds)')
                        ->setDescription('How long to wait for a single AI response before giving up. Raise it if grounded/competitor calls or large responses are timing out.'),
                    NumericField::create('AIRetryAttempts', 'Retry attempts')
                        ->setDescription('Total tries per request on transient failures (rate-limit / 5xx / network). Includes the first attempt.'),
                    NumericField::create('AIRetryBaseDelay', 'Retry base delay (milliseconds)')
                        ->setDescription('Starting backoff between retries; doubles each attempt.')
                ),
                Tab::create(
                    'SearchConsole',
                    'Search Console',
                    TextField::create('GSCProperty', 'Property URL')
                        ->setDescription('e.g. https://www.example.com/ or sc-domain:example.com'),
                    NumericField::create('GSCLookbackDays', 'Lookback window (days)')
                        ->setDescription('How many days of Search Console history each sync pulls. Widens or narrows the window that drives ranking signal and growth baselines.'),
                    NumericField::create('GSCDataLagDays', 'Data lag (days)')
                        ->setDescription('How many recent days to skip, because Google\'s most recent data is incomplete. Usually 2-3; only change if recent days look wrong.'),
                    NumericField::create('GSCMaxQueriesPerPage', 'Top queries stored per page')
                        ->setDescription('How many of each page\'s top search queries are stored and fed to the AI. More gives richer signal but larger, costlier prompts.'),
                    ReadonlyField::create('GSCServiceAccountStatus', 'Service account JSON')
                        ->setValue($this->serviceAccountStatus())
                        ->setDescription('Set the file path via the GSC_SERVICE_ACCOUNT_JSON environment variable '
                            . '(relative to the project root). The service account email must be a user on the property.'),
                    ReadonlyField::create('GSCLastSynced', 'Last synced'),
                    NumericField::create('SnapshotRetentionDays', 'Snapshot retention (days)')
                        ->setDescription('Per-record snapshots older than this are deleted by the daily cleanup. '
                            . '0 or blank keeps them forever. Each record\'s growth baseline (the first snapshot '
                            . 'after its latest AI apply) is always kept so re-optimization decisions stay anchored. '
                            . 'Snapshots for deleted records are removed regardless of this setting.')
                ),
                Tab::create(
                    'BrandVoice',
                    'Brand voice',
                    TextareaField::create('AIContext', 'Business context / brand voice')
                        ->setRows(4)
                        ->setDescription('Describes the business and voice. Prepended to every prompt.'),
                    TextareaField::create('NegativeKeywords', 'Negative keywords')
                        ->setRows(4)
                        ->setDescription('Terms the AI must never use, one per line or comma-separated. '
                            . 'Instructed in every prompt and stripped from generated output as a safety net.'),
                    TextareaField::create('AIAdditionalRules', 'Additional house rules')
                        ->setRows(4)
                        ->setDescription('Extra style or editorial rules appended to the system prompt, one per line. '
                            . 'Added on top of the built-in rules (output HTML not Markdown, never invent facts) - it does not replace them.')
                ),
                Tab::create(
                    'Competitor',
                    'Competitor research',
                    CheckboxField::create('CompetitorResearch', 'Research competitors before generating')
                        ->setDescription('Runs a web search on each record\'s query and builds a brief of what the '
                            . 'top-ranking pages cover. The brief feeds the generator and is shown on each record. '
                            . 'Turn off to generate from the content and brand voice alone.'),
                    NumericField::create('CompetitorCount', 'Competitors to analyse')
                        ->setDescription('How many of the top results each brief summarises. Individual targets can '
                            . 'override this with their own "Competitors to analyse" value.'),
                    TextareaField::create('CompetitorInstructions', 'What the brief should focus on')
                        ->setRows(4)
                        ->setDescription('Steers what the research summarises. Leave blank for the default '
                            . '(main topics, subtopics, heading structure, depth, and gaps). The web search and the '
                            . 'list of source pages are always included.'),
                    DropdownField::create('SearchCountry', 'Search country', Countries::getNames())
                        ->setEmptyString('Global (no country preference)')
                        ->setDescription('Focuses competitor research on results relevant to this country.'),
                    NumericField::create('AIMaxSearchUses', 'Max web searches per research call')
                        ->setDescription('Caps how many web searches the model may run while building one brief - bounds research breadth and cost. Applies to the Anthropic provider; OpenAI and Gemini do not expose a per-call cap.'),
                    NumericField::create('CompetitorMaxAgeDays', 'Reuse cached brief for (days)')
                        ->setDescription('Skip the web search when this record already has a competitor brief younger than this. The single biggest token saving - research runs at most once per record per window, not on every generation.'),
                    NumericField::create('CompetitorMinImpressions', 'Min impressions to research')
                        ->setDescription('Only spend a web search on records with at least this many Search Console impressions. Records with no Search Console data yet are always eligible (there is no ranking signal to gate on).'),
                    NumericField::create('CompetitorPositionMin', 'Research position - from'),
                    NumericField::create('CompetitorPositionMax', 'Research position - to')
                        ->setDescription('Only research records whose average position falls in this band - keep it tighter than the generation opportunity band so the web search is spent where competitor gaps matter most. Records with no Search Console data are exempt.')
                ),
                Tab::create(
                    'Generation',
                    'Generation & targeting',
                    CheckboxField::create('AIAutoApply', 'Auto-apply (hands-off)')
                        ->setDescription('When on, suggestions for targets in Auto mode are applied without review.'),
                    NumericField::create('AIBatchSize', 'Batch size per run'),
                    NumericField::create('AIMinImpressions', 'Min impressions to consider a record'),
                    NumericField::create('AIPositionMin', 'Opportunity position - from'),
                    NumericField::create('AIPositionMax', 'Opportunity position - to')
                        ->setDescription('Records ranking within this position band are prime optimization targets.'),
                    NumericField::create('AICooldownDays', 'Re-optimization cooldown (days)')
                        ->setDescription('Days to wait after touching a record before it can be re-optimized - also the window used to measure whether the change worked.'),
                    NumericField::create('AIGrowthThreshold', 'Working growth threshold (%)')
                        ->setDescription('A re-optimized record whose clicks grew at least this much since the change counts as working and is left alone; below it, the record is optimized again.'),
                    NumericField::create('GSCGrowthClicksFloor', 'Growth measurement clicks floor')
                        ->setDescription('Below this many baseline clicks, growth is measured from impressions instead of clicks, which are too sparse to read as a percentage.'),
                    NumericField::create('AIContextValueLimit', 'Max characters per context field')
                        ->setDescription('Long reference-context field values are truncated to this length before being sent to the AI. Lower to cut token cost; raise to give the model more of large fields.')
                )
            )
        );
    }

    public function canCreate($member = null, $context = []) {
        return self::get()->count() === 0;
    }

    public function canDelete($member = null) {
        return false;
    }

    public function requireDefaultRecords() {
        parent::requireDefaultRecords();
        $settings = self::current();
        $needsWrite = false;
        if (!$settings->CompetitorDefaultsInitialised) {
            $settings->CompetitorResearch = true;
            $settings->CompetitorDefaultsInitialised = true;
            $needsWrite = true;
        }
        // Seed the band/freshness defaults on existing installs so the saving applies on dev/build.
        if (!$settings->CompetitorMaxAgeDays) {
            $needsWrite = true;
        }
        if ($needsWrite) {
            $settings->write();
        }
    }

    /**
     * Absolute path to the Search Console service-account JSON, resolved from the
     * GSC_SERVICE_ACCOUNT_JSON environment variable. Returns '' when unset.
     */
    public static function serviceAccountPath(): string {
        $file = trim((string)Environment::getEnv('GSC_SERVICE_ACCOUNT_JSON'));
        if ($file === '') {
            return '';
        }
        return is_file($file) ? $file : BASE_PATH . '/' . ltrim($file, '/\\');
    }

    private function apiKeyStatus(): string {
        $name = $this->apiKeyEnvName();
        return Environment::getEnv($name) ? 'Set (' . $name . ')' : 'Not set (' . $name . ')';
    }

    private function apiKeyEnvName(): string {
        return match ($this->AIProvider ?: 'gemini') {
            'openai' => 'OPENAI_KEY',
            'anthropic' => 'ANTHROPIC_KEY',
            default => 'GEMINI_KEY',
        };
    }

    private function serviceAccountStatus(): string {
        $path = self::serviceAccountPath();
        if ($path === '') {
            return 'Not set (GSC_SERVICE_ACCOUNT_JSON is empty)';
        }
        return is_file($path) ? 'Found: ' . $path : 'File not found: ' . $path;
    }
}
