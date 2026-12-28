<?php

namespace Database\Seeders;

use App\Ai\Pricing;
use App\Enums\EventStatus;
use App\Enums\SearchKind;
use App\Enums\SearchStatus;
use App\Models\Activity;
use App\Models\ActivityNote;
use App\Models\ActivityPhoto;
use App\Models\AiUsage;
use App\Models\ChecklistItem;
use App\Models\Event;
use App\Models\Search;
use App\Models\Source;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\TextUsage;

/**
 * A made-up family's month with Sunshine, so every page has something to show: four weekly scans of an invented town
 * and two other places, what they made of the events, two ad hoc searches, watched pages and what each run cost.
 * Nothing here calls the AI or the web: the runs' usage is written as rows, with made-up token counts.
 *
 * Dates are counted from today where the user lives, so it looks the same whenever it is seeded.
 */
class DemoSeeder extends Seeder
{
    protected const HOME = 'Riverton, OR';

    protected const NEARBY = 'Cedar Grove, OR';

    protected const CITY = 'Bayport, WA';

    /**
     * The run of a scan each town's events come from, and the region written the way the scout writes it.
     */
    protected const TOWNS = [
        'Riverton' => ['place' => self::HOME, 'region' => 'Oregon'],
        'Cedar Grove' => ['place' => self::NEARBY, 'region' => 'Oregon'],
        'Bayport' => ['place' => self::CITY, 'region' => 'Washington'],
    ];

    protected User $user;

    protected CarbonImmutable $today;

    /**
     * @var array<string, Activity>
     */
    protected array $activities = [];

    /**
     * The scout's runs, by search and the place each one searched.
     *
     * @var array<int, array<string, AiUsage>>
     */
    protected array $runs = [];

    public function run(User $user): void
    {
        $this->user = $user;

        $this->preferences();

        $this->today = $this->user->today();

        $sources = $this->watchedSources();
        $scans = $this->scans($sources);

        $this->scanEvents($scans);
        $this->tripSearch();
        $this->rainyDaySearch();
        $this->notesChecklistsAndPhotos();
    }

    protected function preferences(): void
    {
        $this->user->forceFill([
            'home_location' => self::HOME,
            'places' => [
                ['location' => self::NEARBY, 'note' => null],
                ['location' => self::CITY, 'note' => 'Only for big concerts and festivals'],
            ],
            'timezone' => 'America/Los_Angeles',
            'landing_day' => CarbonInterface::THURSDAY,
            'free_all_day' => [CarbonInterface::SATURDAY, CarbonInterface::SUNDAY],
            'free_evenings' => [CarbonInterface::WEDNESDAY, CarbonInterface::FRIDAY],
            'interests' => ['farmers markets', 'live music', 'college basketball', 'crafts for kids', 'easy hikes'],
            'avoid' => ['21 and over', 'motor sports'],
            'budget' => 'Free, or under $20 a person',
            'taste_profile' => implode("\n", [
                '- Says yes to outdoor markets and acoustic music, most of all on Saturday mornings.',
                '- Goes to college basketball home games on Friday evenings and rates them highly.',
                '- Hands-on classes for the kids are a maybe: fine when they run under an hour.',
                '- Skips anything loud, late or 21 and over.',
                '- Lets talks and exhibitions pass unless there is something for the kids to do.',
            ]),
            'taste_profiled_at' => now(),
        ])->save();
    }

    /**
     * The pages every scan opens, as the latest scan left them.
     *
     * @return Collection<int, Source>
     */
    protected function watchedSources(): Collection
    {
        $checked = $this->scanStarted(0)->addMinutes(2);

        $sources = [
            ['name' => 'Riverton Public Library', 'url' => 'https://library.example.org/events', 'page_read' => true, 'events_read' => 14, 'read_note' => 'Fourteen events in range, six of them at times they can go out.', 'check_note' => 'Storytime & Crafts on Sunday included. The weekday morning sessions are left out, as they aren\'t free then.'],
            ['name' => 'Ridgebacks Athletics', 'url' => 'https://athletics.example.org/calendar', 'page_read' => true, 'events_read' => 5, 'read_note' => 'Five home games in range.', 'check_note' => 'Both Friday home games and the Wednesday one included. Away games left out.'],
            ['name' => 'Explore Riverton', 'url' => 'https://explore.example.org/riverton/events/{date:Y/m/d}', 'page_read' => true, 'events_read' => 23, 'read_note' => 'Read for each of its 12 days.', 'check_note' => 'The contra dance and the open mic included. Most of the rest are 21 and over or on days they aren\'t free.'],
            ['name' => 'Mill Pond Park', 'url' => 'https://parks.example.org/mill-pond', 'needs_browser' => true, 'page_read' => true, 'events_read' => 4, 'read_note' => 'Four events in range.', 'check_note' => 'The fun run included. The volunteer work party is left out.'],
            ['name' => 'Grand Theater', 'url' => 'https://grandtheater.example.org/whats-on', 'page_read' => false, 'read_note' => 'It answered Sunshine with 503.', 'check_note' => 'The page didn\'t load, so the comedy showcase comes from a web search instead.'],
            ['name' => 'Cedar Grove community calendar', 'url' => 'https://cedargrove.example.org/events.ics', 'place' => self::NEARBY, 'page_read' => true, 'events_read' => 8, 'read_note' => 'Eight events in range.', 'check_note' => 'The makers market and the birding walk included.'],
            ['name' => 'Bayport Arena', 'url' => 'https://arena.example.org/shows', 'place' => self::CITY, 'page_read' => true, 'read_note' => 'Sunshine doesn\'t read application/pdf.', 'check_note' => 'One concert in range, included. The other dates are sold out.'],
            ['name' => 'Riverton Gazette weekend guide', 'url' => 'https://gazette.example.com/weekend/feed', 'checked_at' => null, 'created_at' => now()->subHours(3)],
        ];

        return collect($sources)->map(fn (array $source): Source => Source::factory()->for($this->user)->create([
            'checked_at' => $checked,
            'created_at' => $this->scanStarted(3)->subDays(2),
            ...$source,
        ]));
    }

    /**
     * Four weekly scans, the latest on the user's last landing day, each with a run near home and one for each of
     * their other places.
     *
     * @param  Collection<int, Source>  $sources
     * @return array<int, Search> By how many weeks ago each one ran.
     */
    protected function scans(Collection $sources): array
    {
        $scans = [];

        foreach ([3, 2, 1, 0] as $weeksAgo) {
            $started = $this->scanStarted($weeksAgo);

            $scans[$weeksAgo] = $scan = Search::factory()->for($this->user)->create([
                'kind' => SearchKind::Discovery,
                'location' => self::HOME,
                'starts_on' => $started->setTimezone($this->user->timezone)->toDateString(),
                'ends_on' => $started->setTimezone($this->user->timezone)->addDays(config('sunshine.discovery.days_ahead'))->toDateString(),
                'status' => SearchStatus::Completed,
                'created_at' => $started,
                'updated_at' => $started->addMinutes(7),
            ]);

            $this->usage($started, config('sunshine.taste.model'), [
                'purpose' => AiUsage::TASTE_PROFILE,
                'location' => self::HOME,
                'input_tokens' => fake()->numberBetween(6_000, 11_000),
                'output_tokens' => fake()->numberBetween(300, 450),
            ]);

            foreach ([self::HOME, self::NEARBY, self::CITY] as $run => $place) {
                $pages = $sources->filter(fn (Source $source): bool => ($source->place ?? self::HOME) === $place && $source->checked_at !== null);

                $this->scoutRun($scan, $place, $pages, $started->addMinutes($run * 2 + 1));
            }
        }

        return $scans;
    }

    /**
     * What the scans found, and what the family made of it. `weeks` counts from the week ahead: 0 is the next time
     * that weekday comes (today included), 1 the one after, and below 0 the ones gone by.
     *
     * @param  array<int, Search>  $scans
     */
    protected function scanEvents(array $scans): void
    {
        $market = [
            'title' => 'Riverton Farmers Market', 'weekday' => CarbonInterface::SATURDAY, 'time' => '8:00 AM – 1:00 PM', 'venue' => 'Alder Street Plaza', 'category' => 'Market', 'cost' => 'Free',
            'description' => 'About sixty stalls of produce, bread and crafts, with a band on the plaza stage from 10.',
            'reason' => 'A Saturday morning market with live music.',
        ];

        $mens = [
            'activity' => 'Ridgebacks Men\'s Basketball', 'time' => '7:00 PM', 'venue' => 'Ridgeback Arena', 'category' => 'Sports', 'cost' => '$8', 'url' => 'https://athletics.example.org/calendar',
            'description' => 'A Riverton State home game. Doors open an hour before tip-off, and kids under five get in free.',
            'reason' => 'College basketball, on an evening you\'re free.',
        ];

        $events = [
            // Three weeks ago.
            [...$market, 'weeks' => -3, 'status' => EventStatus::Went, 'rating' => 5, 'retrospective' => 'Got there at nine and the peaches were still in. The kids danced to the fiddle band.'],
            ['title' => 'Quilt Guild Annual Show', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => -3, 'time' => '10:00 AM', 'venue' => 'Riverton Grange Hall', 'category' => 'Exhibition', 'cost' => '$5',
                'description' => 'More than a hundred quilts by local makers, with a raffle and a table for trying a stitch.',
                'reason' => 'Crafts, and cheap, though more for looking than doing.'],
            ['title' => 'Demolition Derby Night', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => -3, 'time' => '6:00 PM', 'venue' => 'Riverton Speedway', 'category' => 'Sports', 'cost' => '$18',
                'description' => 'Four heats and a final under the lights, with food trucks in the infield.',
                'reason' => 'A big local night out that fits the budget.', 'is_wildcard' => true,
                'status' => EventStatus::NotForUs, 'note' => 'Far too loud.'],
            ['title' => 'Local Rail History: An Evening Talk', 'weekday' => CarbonInterface::WEDNESDAY, 'weeks' => -3, 'time' => '6:30 PM', 'venue' => 'Riverton Heritage Museum', 'category' => 'Talk', 'cost' => 'Free',
                'description' => 'The museum\'s curator on the branch line that built the town, with photographs from the archive.',
                'reason' => 'Free, and on an evening you\'re free.', 'is_wildcard' => true],

            // Two weeks ago.
            [...$mens, 'title' => 'Ridgebacks Men\'s Basketball vs. Bayport', 'weekday' => CarbonInterface::FRIDAY, 'weeks' => -2, 'status' => EventStatus::Went, 'rating' => 5, 'retrospective' => 'Won in overtime. Section 104 is right behind the band, which the kids loved.'],
            ['title' => 'Pottery Night for Families', 'weekday' => CarbonInterface::WEDNESDAY, 'weeks' => -2, 'time' => '6:00 PM', 'venue' => 'Kiln & Clay Studio', 'category' => 'Class', 'cost' => '$15 a person',
                'description' => 'Two hours at the wheel with an instructor. Pieces are fired and ready to pick up a week later.',
                'reason' => 'Crafts for kids, in the evening.',
                'status' => EventStatus::Went, 'rating' => 3, 'retrospective' => 'Fun for the first hour. Two hours was too long for the little one.'],
            ['title' => 'Lantern Walk at Mill Pond', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => -2, 'time' => '5:30 PM', 'venue' => 'Mill Pond Park', 'category' => 'Festival', 'cost' => 'Free', 'url' => 'https://parks.example.org/mill-pond',
                'description' => 'Make a paper lantern at the boathouse, then walk the pond loop at dusk with a brass band at the far end.',
                'reason' => 'Something to make and an easy walk, both free.',
                'status' => EventStatus::Went, 'rating' => 4, 'retrospective' => 'Lovely. Bring your own candle next time, they ran out early.'],

            // Last week.
            [...$market, 'weeks' => -1, 'status' => EventStatus::Went, 'rating' => 4, 'retrospective' => 'Busier than last time. Parked on Alder Street and walked.'],
            ['title' => 'Riverton Symphony Family Matinee', 'weekday' => CarbonInterface::SUNDAY, 'weeks' => -1, 'time' => '2:00 PM', 'venue' => 'Grand Theater', 'category' => 'Music', 'cost' => '$12',
                'description' => 'An hour of short pieces picked for children, with a chance to try the instruments afterwards.',
                'reason' => 'Live music made for kids, on a Sunday afternoon.',
                'status' => EventStatus::Missed],
            ['title' => 'Bluegrass on the Green', 'weekday' => CarbonInterface::SUNDAY, 'weeks' => -1, 'time' => '3:00 PM', 'venue' => 'Cedar Grove Town Green', 'city' => 'Cedar Grove', 'category' => 'Music', 'cost' => 'Free',
                'description' => 'Three local bands on the bandstand. Bring a blanket.',
                'reason' => 'Free acoustic music outdoors.',
                'status' => EventStatus::Interested],
            ['title' => 'Trivia Night at the Copper Still', 'weekday' => CarbonInterface::WEDNESDAY, 'weeks' => -1, 'time' => '7:00 PM', 'venue' => 'Copper Still Taproom', 'category' => 'Games', 'cost' => 'Free',
                'description' => 'Teams of up to six, six rounds, and a bar tab for the winners.',
                'reason' => 'Free, on an evening you\'re free.', 'is_wildcard' => true,
                'status' => EventStatus::NotForUs, 'note' => '21 and over.'],

            // This week.
            [...$market, 'weeks' => 0, 'scan' => 1],
            ['title' => 'Family Hike: Heron Marsh Loop', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => 0, 'time' => '10:00 AM', 'venue' => 'Heron Marsh Trailhead', 'city' => 'Cedar Grove', 'category' => 'Outdoors', 'cost' => 'Free',
                'description' => 'A two-mile flat loop led by a volunteer naturalist, at a pace for small legs.',
                'reason' => 'An easy hike with a guide, and free.'],
            ['title' => 'Sunday Jazz Brunch with the Alder Street Trio', 'weekday' => CarbonInterface::SUNDAY, 'weeks' => 0, 'time' => '11:00 AM', 'venue' => 'Mill Pond Café', 'category' => 'Music', 'cost' => 'No cover',
                'description' => 'The trio plays two sets on the terrace while the kitchen does its weekend menu.',
                'reason' => 'Live music at a family-friendly hour.',
                'status' => EventStatus::Interested, 'scan' => 1],
            ['title' => 'Kids\' Clay Studio Drop-In', 'weekday' => CarbonInterface::SUNDAY, 'weeks' => 0, 'time' => '1:00 PM', 'venue' => 'Kiln & Clay Studio', 'category' => 'Class', 'cost' => '$12',
                'description' => 'Forty-five minutes of hand-building for ages four and up. No booking needed.',
                'reason' => 'A shorter go at the studio whose two-hour night ran long for you.'],
            ['title' => 'Open Mic Night', 'weekday' => CarbonInterface::WEDNESDAY, 'weeks' => 0, 'time' => '6:30 PM', 'venue' => 'Second Story Books', 'category' => 'Music', 'cost' => 'Free',
                'description' => 'Songs, poems and the odd magic trick among the shelves. Sign up at the till from six.',
                'reason' => 'Not your usual, but it is early, free and all ages.', 'is_wildcard' => true],
            ['title' => 'Ridgebacks Women\'s Basketball vs. Bayport', 'activity' => 'Ridgebacks Women\'s Basketball', 'weekday' => CarbonInterface::FRIDAY, 'weeks' => 0, 'time' => '7:00 PM', 'venue' => 'Ridgeback Arena', 'category' => 'Sports', 'cost' => '$8', 'url' => 'https://athletics.example.org/calendar',
                'description' => 'A Riverton State home game, with a youth team playing at half-time.',
                'reason' => 'College basketball, on an evening you\'re free.'],
            ['title' => 'Late Night Comedy Showcase', 'weekday' => CarbonInterface::FRIDAY, 'weeks' => 0, 'time' => '9:30 PM', 'venue' => 'Grand Theater', 'category' => 'Comedy', 'cost' => '$20',
                'description' => 'Five touring comics and a local host.',
                'reason' => 'A night out within the budget.', 'is_wildcard' => true,
                'status' => EventStatus::NotForUs, 'note' => 'Starts too late for the kids.'],

            // Next week.
            [...$market, 'weeks' => 1, 'status' => EventStatus::Interested],
            ['title' => 'Cedar Grove Makers Market', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => 1, 'time' => '10:00 AM – 4:00 PM', 'venue' => 'Cedar Grove Community Hall', 'city' => 'Cedar Grove', 'category' => 'Market', 'cost' => 'Free', 'url' => 'https://cedargrove.example.org/events',
                'description' => 'Forty makers selling ceramics, prints and woodwork, with a table where children can print a card.',
                'reason' => 'A market with something for the kids to make.'],
            ['title' => 'Riverside Fun Run 5K', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => 1, 'time' => '9:00 AM', 'venue' => 'Mill Pond Park', 'category' => 'Sports', 'cost' => '$15', 'url' => 'https://parks.example.org/mill-pond',
                'description' => 'A flat course along the river path, with a one-mile dash for children first.',
                'reason' => 'Outdoors, with a race for the kids.',
                'hidden' => true],
            ['title' => 'Stargazing at Kettle Ridge', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => 1, 'time' => '8:00 PM', 'venue' => 'Kettle Ridge Lookout', 'category' => 'Outdoors', 'cost' => 'Free',
                'description' => 'The astronomy club sets up six telescopes at the lookout. Dress warmly, and bring a red torch if you have one.',
                'reason' => 'Later than you usually go out, but free and good with children.', 'is_wildcard' => true],
            ['title' => 'Bayport Folk Festival', 'weekday' => CarbonInterface::SATURDAY, 'weeks' => 1, 'time' => 'Noon – 10:00 PM', 'venue' => 'Bayport Waterfront Park', 'city' => 'Bayport', 'category' => 'Festival', 'cost' => '$25, kids free',
                'description' => 'Two stages on the water, a children\'s tent and a fiddle workshop in the afternoon.',
                'reason' => 'A big festival of the music you go to, worth the drive.',
                'status' => EventStatus::Interested, 'hidden' => true],
            ['title' => 'Storytime & Crafts', 'weekday' => CarbonInterface::SUNDAY, 'weeks' => 1, 'time' => '2:00 PM', 'venue' => 'Riverton Public Library', 'category' => 'Kids', 'cost' => 'Free', 'url' => 'https://library.example.org/events',
                'description' => 'Two picture books read aloud, then a craft to take home. For ages three to eight.',
                'reason' => 'Crafts for kids, on a Sunday afternoon.'],
            ['title' => 'Guided Birding Walk', 'weekday' => CarbonInterface::SUNDAY, 'weeks' => 1, 'time' => '9:00 AM', 'venue' => 'Heron Marsh Trailhead', 'city' => 'Cedar Grove', 'category' => 'Outdoors', 'cost' => 'Free', 'url' => 'https://cedargrove.example.org/events',
                'description' => 'An hour on the boardwalk with the birding society, who lend binoculars.',
                'reason' => 'An easy walk with something to look for.'],
            ['title' => 'Community Contra Dance', 'weekday' => CarbonInterface::WEDNESDAY, 'weeks' => 1, 'time' => '7:00 PM', 'venue' => 'Riverton Grange Hall', 'category' => 'Dance', 'cost' => '$10',
                'description' => 'A caller teaches every dance, with a live string band. No partner or experience needed.',
                'reason' => 'Live fiddle music, and beginners and children are welcome.', 'is_wildcard' => true],
            [...$mens, 'title' => 'Ridgebacks Men\'s Basketball vs. Cedar Grove', 'weekday' => CarbonInterface::FRIDAY, 'weeks' => 1, 'status' => EventStatus::Interested],
            ['title' => 'The Lowland Ramblers in Concert', 'weekday' => CarbonInterface::FRIDAY, 'weeks' => 1, 'time' => '8:00 PM', 'venue' => 'Bayport Arena', 'city' => 'Bayport', 'category' => 'Music', 'cost' => 'From $32', 'url' => 'https://arena.example.org/shows',
                'description' => 'The six-piece string band on their only stop in the region this season.',
                'reason' => 'A big concert of the music you go to.'],
        ];

        foreach ($events as $event) {
            $weeksAgo = $event['scan'] ?? max(0, -$event['weeks']);

            $this->found($scans[$weeksAgo], [...$event, 'starts_on' => $this->day($event['weekday'], $event['weeks'])]);
        }

        $this->activity('Demolition Derby Night', 'Riverton')->avoid('Too loud for the kids.');
    }

    /**
     * An ad hoc search for a weekend away, with a page of its own to check.
     */
    protected function tripSearch(): void
    {
        $friday = $this->day(CarbonInterface::FRIDAY, 3);
        $started = CarbonImmutable::now()->subDays(2);

        $search = Search::factory()->for($this->user)->create([
            'location' => self::CITY,
            'starts_on' => $friday,
            'ends_on' => $friday->addDays(2),
            'direction' => 'A weekend away with the kids. Anything by the water, and one dinner with music.',
            'status' => SearchStatus::Completed,
            'created_at' => $started,
            'updated_at' => $started->addMinutes(3),
        ]);

        $schedule = Source::factory()->for($this->user)->for($search)->create([
            'name' => 'Bayport Harbor Days',
            'url' => 'https://harbordays.example.org/schedule',
            'checked_at' => $started->addMinutes(3),
            'page_read' => true,
            'events_read' => 11,
            'read_note' => 'Eleven events over the three days.',
            'check_note' => 'The tall ships parade and the night market included. The beer garden and the fireworks cruise are left out.',
        ]);

        $this->scoutRun($search, self::CITY, collect([$schedule]), $started->addMinute());

        $events = [
            ['title' => 'Dinner & Bluegrass at the Cannery', 'starts_on' => $friday, 'time' => '6:30 PM', 'venue' => 'The Cannery', 'category' => 'Music', 'cost' => '$35',
                'description' => 'A set menu at long tables with a four-piece band. Children eat for half.',
                'reason' => 'The dinner with music you asked for.'],
            ['title' => 'Harbor Days: Tall Ships Parade', 'starts_on' => $friday->addDay(), 'time' => '11:00 AM', 'venue' => 'Bayport Harbor', 'category' => 'Festival', 'cost' => 'Free', 'url' => 'https://harbordays.example.org/schedule',
                'description' => 'Nine sailing ships come in past the breakwater. The best view is from the north pier.',
                'reason' => 'By the water, free, and the main event of the weekend.',
                'status' => EventStatus::Interested],
            ['title' => 'Bayport Night Market', 'starts_on' => $friday->addDay(), 'time' => '5:00 PM – 10:00 PM', 'venue' => 'Pier 4', 'category' => 'Market', 'cost' => 'Free', 'url' => 'https://harbordays.example.org/schedule',
                'description' => 'Food stalls and makers under string lights, with buskers along the pier.',
                'reason' => 'A market, which you go to at home.'],
            ['title' => 'Waterfront Carousel Late Hours', 'starts_on' => $friday->addDay(), 'time' => 'Until 9:00 PM', 'venue' => 'Bayport Waterfront Park', 'category' => 'Kids', 'cost' => '$3 a ride',
                'description' => 'The restored carousel stays open into the evening for the festival.',
                'reason' => 'Cheap, and next to the night market.',
                'status' => EventStatus::NotForUs, 'note' => 'Did it last time.'],
            ['title' => 'Tide Pool Walk with a Ranger', 'starts_on' => $friday->addDays(2), 'time' => '9:30 AM', 'venue' => 'Gull Point State Park', 'category' => 'Outdoors', 'cost' => 'Free',
                'description' => 'An hour on the rocks at low tide. Wear shoes that can get wet.',
                'reason' => 'By the water, with a guide, before the drive home.',
                'status' => EventStatus::Interested],
        ];

        foreach ($events as $event) {
            $this->found($search, [...$event, 'city' => 'Bayport']);
        }
    }

    /**
     * An ad hoc search near home for something specific.
     */
    protected function rainyDaySearch(): void
    {
        $saturday = $this->day(CarbonInterface::SATURDAY);
        $started = CarbonImmutable::now()->subDays(5);

        $search = Search::factory()->for($this->user)->create([
            'location' => self::HOME,
            'starts_on' => $saturday,
            'ends_on' => $saturday,
            'direction' => 'Something indoors for a rainy Saturday with a four-year-old and a seven-year-old.',
            'status' => SearchStatus::Completed,
            'created_at' => $started,
            'updated_at' => $started->addMinutes(2),
        ]);

        $this->scoutRun($search, self::HOME, collect(), $started->addMinute());

        $events = [
            ['title' => 'Bounce House Open Play', 'time' => '10:00 AM – Noon', 'venue' => 'Riverton Recreation Center', 'category' => 'Kids', 'cost' => '$10 a child',
                'description' => 'The gym is filled with inflatables for ages two to ten. Socks are required.',
                'reason' => 'Indoors, and both ages can join in.'],
            ['title' => 'Build-a-Boat Day', 'time' => '11:00 AM', 'venue' => 'Riverton Children\'s Museum', 'category' => 'Kids', 'cost' => '$9',
                'description' => 'Build a boat from corks and card, then race it down the museum\'s water table.',
                'reason' => 'Something to make, indoors, for both ages.',
                'status' => EventStatus::Interested],
            ['title' => 'Family Matinee: Animated Shorts', 'time' => '2:00 PM', 'venue' => 'Grand Theater', 'category' => 'Film', 'cost' => '$6',
                'description' => 'Seventy minutes of short films from around the world, picked for ages four and up.',
                'reason' => 'Indoors and short enough for the younger one.'],
        ];

        foreach ($events as $event) {
            $this->found($search, [...$event, 'starts_on' => $saturday]);
        }
    }

    /**
     * What the family added to the activities they keep going back to.
     */
    protected function notesChecklistsAndPhotos(): void
    {
        $market = $this->activity('Riverton Farmers Market', 'Riverton');
        $basketball = $this->activity('Ridgebacks Men\'s Basketball', 'Riverton');
        $lanterns = $this->activity('Lantern Walk at Mill Pond', 'Riverton');

        foreach (['Get there before nine, the car park fills up.', 'The tamale stand only takes cash.'] as $note) {
            ActivityNote::factory()->for($market)->create(['body' => $note]);
        }

        ActivityNote::factory()->for($basketball)->create(['body' => 'Sit in section 104, behind the band. Only clear bags get through the door.']);

        $toBring = collect(['Bring cash', 'Tote bags', 'Sunscreen'])
            ->map(fn (string $label, int $sort): ChecklistItem => ChecklistItem::factory()->for($market)->create(['label' => $label, 'sort' => $sort + 1]));

        foreach (['Buy tickets ahead', 'Clear bag'] as $sort => $label) {
            ChecklistItem::factory()->for($basketball)->create(['label' => $label, 'sort' => $sort + 1]);
        }

        $market->events()
            ->where('status', EventStatus::Interested)
            ->get()
            ->each(fn (Event $event) => $event->update(['checked_items' => $toBring->take(2)->pluck('id')->all()]));

        $visits = fn (Activity $activity): Collection => $activity->visits()->orderBy('starts_on')->get();

        $this->photo($market, $visits($market)->first(), 'farmers-market-stalls', 'The peach stall', [250, 204, 21], [234, 88, 12]);
        $this->photo($market, $visits($market)->last(), 'farmers-market-band', 'The fiddle band on the plaza', [163, 230, 53], [21, 128, 61]);
        $this->photo($basketball, $visits($basketball)->first(), 'basketball-overtime', 'Overtime, from section 104', [251, 146, 60], [124, 45, 18]);
        $this->photo($lanterns, $visits($lanterns)->first(), 'lantern-walk', 'Lanterns on the pond loop', [253, 224, 71], [30, 27, 75]);
    }

    /**
     * Save an event a search found, as part of its activity, marked the way the family left it.
     *
     * @param  array<string, mixed>  $event
     */
    protected function found(Search $search, array $event): Event
    {
        $city = $event['city'] ?? 'Riverton';
        $status = $event['status'] ?? null;
        $place = ['city' => $city, 'region' => self::TOWNS[$city]['region'], 'country' => 'US'];
        $after = in_array($status, [EventStatus::Went, EventStatus::Missed], true);
        $marked = ($after ? CarbonImmutable::parse($event['starts_on']->toDateString()) : $search->created_at)->addDay()->min(now());

        return Event::factory()->for($search)->create([
            ...$place,
            'ai_usage_id' => ($this->runs[$search->id][self::TOWNS[$city]['place']] ?? null)?->id,
            'activity_id' => $this->activity($event['activity'] ?? $event['title'], $city, [...$place, ...$event])->id,
            'title' => $event['title'],
            'description' => $event['description'],
            'starts_on' => $event['starts_on'],
            'time' => $event['time'],
            'venue' => $event['venue'],
            'category' => $event['category'],
            'cost' => $event['cost'],
            'url' => $event['url'] ?? 'https://explore.example.org/events/'.Str::slug($event['title']),
            'reason' => $event['reason'],
            'is_wildcard' => $event['is_wildcard'] ?? false,
            'status' => $status,
            'note' => $event['note'] ?? null,
            'rating' => $event['rating'] ?? null,
            'retrospective' => $event['retrospective'] ?? null,
            'marked_at' => $status ? $marked : null,
            'hidden_at' => ($event['hidden'] ?? false) ? $search->created_at->addDay()->min(now()) : null,
            'created_at' => $search->updated_at,
            'updated_at' => $status ? $marked : $search->updated_at,
        ]);
    }

    /**
     * The user's activity with this title in this town, made from the first event found for it.
     *
     * @param  array<string, mixed>  $details
     */
    protected function activity(string $title, string $city, array $details = []): Activity
    {
        return $this->activities[Activity::key($title, $city)] ??= Activity::factory()->for($this->user)->create([
            ...array_intersect_key($details, array_flip(['description', 'venue', 'city', 'region', 'country', 'category'])),
            'title' => $title,
        ]);
    }

    /**
     * One run of the scout for a search, after Sunshine's own reads of the pages that run opens.
     *
     * @param  Collection<int, Source>  $pages
     */
    protected function scoutRun(Search $search, string $place, Collection $pages, CarbonInterface $at): void
    {
        foreach ($pages->where('events_read', '!==', null) as $page) {
            $this->usage($at, config('sunshine.pages.reader_model'), [
                'search_id' => $search->id,
                'source_id' => $page->id,
                'location' => $place,
                'input_tokens' => fake()->numberBetween(6_000, 38_000),
                'output_tokens' => fake()->numberBetween(500, 2_400),
            ]);
        }

        $input = fake()->numberBetween(220_000, 410_000);

        $this->runs[$search->id][$place] = $this->usage($at->addMinute(), config('ai.providers.anthropic.models.text.default'), [
            'search_id' => $search->id,
            'location' => $place,
            'input_tokens' => $input,
            'cache_write_tokens' => (int) ($input * 0.14),
            'cache_read_tokens' => (int) ($input * 0.78),
            'output_tokens' => fake()->numberBetween(4_500, 9_000),
            'web_searches' => fake()->numberBetween(4, 10),
            'pages_fetched' => $pages->where('events_read', null)->count() + fake()->numberBetween(0, 2),
        ]);
    }

    /**
     * Record an AI run's usage, priced the way the app prices a real one.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function usage(CarbonInterface $at, string $model, array $attributes): AiUsage
    {
        $attributes += ['cache_write_tokens' => 0, 'cache_read_tokens' => 0, 'web_searches' => 0, 'pages_fetched' => 0];

        $tokens = new TextUsage($attributes['input_tokens'], $attributes['output_tokens'], $attributes['cache_read_tokens'], $attributes['cache_write_tokens']);

        $usage = (new AiUsage)->forceFill([
            'user_id' => $this->user->id,
            'provider' => 'anthropic',
            'model' => $model,
            ...$attributes,
            'cost' => Pricing::cost($model, $tokens, $attributes['web_searches']),
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        $usage->save();

        return $usage;
    }

    /**
     * A placeholder picture on the photos disk, standing in for a family photo. Skipped where PHP has no GD.
     *
     * @param  array{int, int, int}  $top
     * @param  array{int, int, int}  $bottom
     */
    protected function photo(Activity $activity, ?Event $visit, string $name, string $caption, array $top, array $bottom): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            return;
        }

        [$width, $height] = [1200, 800];
        $image = imagecreatetruecolor($width, $height);

        for ($y = 0; $y < $height; $y++) {
            $mix = fn (int $channel): int => (int) round($top[$channel] + ($bottom[$channel] - $top[$channel]) * $y / $height);

            imageline($image, 0, $y, $width, $y, imagecolorallocate($image, $mix(0), $mix(1), $mix(2)));
        }

        imagefilledellipse($image, 900, 240, 220, 220, imagecolorallocatealpha($image, 255, 255, 255, 70));

        ob_start();
        imagejpeg($image, null, 85);
        $path = "activity-photos/demo-{$name}.jpg";

        Storage::disk(ActivityPhoto::disk())->put($path, (string) ob_get_clean());

        ActivityPhoto::factory()->for($activity)->create(['event_id' => $visit?->id, 'path' => $path, 'caption' => $caption]);
    }

    /**
     * When the weekly scan ran this many weeks ago: just after midnight where the user lives, on their landing day.
     */
    protected function scanStarted(int $weeksAgo): CarbonImmutable
    {
        return $this->user->lastLandingDay()->subWeeks($weeksAgo)->addMinutes(5)->utc();
    }

    /**
     * The next time a day of the week comes, today included, moved on or back by whole weeks.
     */
    protected function day(int $weekday, int $weeks = 0): CarbonImmutable
    {
        return $this->today->addDays(($weekday - $this->today->dayOfWeek + 7) % 7)->addWeeks($weeks);
    }
}
