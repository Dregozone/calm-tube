<?php

use App\Models\ReadingListCourse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->actingAs(calmUser());
    configureReadingList();
    config()->set('calm-tube.refresh.retry_delay', 0);
});

it('is in the navigation', function (): void {
    $this->get(route('feed'))->assertSee(route('courses.index'));
});

it('says where the courses come from', function (): void {
    $this->get(route('courses.index'))
        ->assertOk()
        ->assertSee('Courses')
        ->assertSee('The courses on your reading list');
});

it('shows each course with its duration, progress and notes', function (): void {
    ReadingListCourse::factory()->create([
        'title' => 'Laravel from scratch',
        'estimated_minutes' => 390,
        'percent_complete' => 40,
        'notes' => 'Skip the first module',
    ]);

    $this->get(route('courses.index'))
        ->assertSee('Laravel from scratch')
        ->assertSee('6 h 30 m')
        ->assertSee('40%')
        ->assertSee('Skip the first module');
});

it('opens a course in a new tab', function (): void {
    ReadingListCourse::factory()->create(['url' => 'https://example.com/laravel-course']);

    $this->get(route('courses.index'))
        ->assertSee('Start the course')
        ->assertSee('href="https://example.com/laravel-course"', escape: false)
        ->assertSee('target="_blank"', escape: false)
        ->assertSee('rel="noopener"', escape: false);
});

it('leaves out what it does not know', function (): void {
    ReadingListCourse::factory()->create(['url' => null, 'estimated_minutes' => null]);

    $this->get(route('courses.index'))
        ->assertDontSee('Start the course')
        ->assertDontSee(' h ');
});

it('puts courses in progress first, then the most important and urgent', function (): void {
    ReadingListCourse::factory()->create(['title' => 'Low priority', 'important' => 2, 'urgent' => 2, 'position' => 0]);
    ReadingListCourse::factory()->create(['title' => 'High priority', 'important' => 9, 'urgent' => 8, 'position' => 1]);
    ReadingListCourse::factory()->create(['title' => 'Started', 'important' => 1, 'urgent' => 1, 'percent_complete' => 10, 'position' => 2]);
    ReadingListCourse::factory()->create(['title' => 'Also high', 'important' => 8, 'urgent' => 9, 'position' => 3]);

    $this->get(route('courses.index'))
        ->assertSeeInOrder(['Started', 'High priority', 'Also high', 'Low priority']);
});

it('collapses finished courses into a group of their own', function (int $percent): void {
    ReadingListCourse::factory()->create(['title' => 'Still going', 'important' => 1, 'urgent' => 1]);
    ReadingListCourse::factory()->create(['title' => 'All done', 'important' => 9, 'urgent' => 9, 'percent_complete' => $percent]);

    $this->get(route('courses.index'))
        ->assertSeeInOrder(['Still going', 'data-finished-courses', 'Finished', 'All done'], escape: false)
        ->assertDontSee('<details open', escape: false);
})->with([90, 95, 100]);

it('has no finished group when nothing is finished', function (): void {
    ReadingListCourse::factory()->create(['percent_complete' => 89]);

    $this->get(route('courses.index'))->assertDontSee('data-finished-courses', escape: false);
});

describe('notes', function (): void {
    it('shows rich-text notes as text, without their markup', function (): void {
        ReadingListCourse::factory()->create([
            'notes' => '<p>Skip <strong>the first</strong> module</p><ul><li>Then do the labs</li></ul><script>alert("hi")</script>',
        ]);

        $this->get(route('courses.index'))
            ->assertSee('Skip the first module')
            ->assertSee('• Then do the labs')
            ->assertDontSee('<strong>', escape: false)
            ->assertDontSee('&lt;strong&gt;', escape: false)
            ->assertDontSee('&lt;p&gt;', escape: false)
            ->assertDontSee('alert(');
    });

    it('keeps the address of a link in the notes, as a link', function (): void {
        ReadingListCourse::factory()->create([
            'notes' => 'Slides: <a href="https://example.com/slides" onclick="steal()">here</a> &amp; more',
        ]);

        $this->get(route('courses.index'))
            ->assertSee('here (<a href="https://example.com/slides" target="_blank" rel="noopener noreferrer"', escape: false)
            ->assertSee('&amp; more', escape: false)
            ->assertDontSee('steal()');
    });
});

describe('the course to pick up', function (): void {
    it('leads with the course you last moved on', function (): void {
        ReadingListCourse::factory()->create(['title' => 'Started long ago', 'percent_complete' => 50, 'progress_recorded_at' => now()->subMonth(), 'important' => 9, 'urgent' => 9]);
        ReadingListCourse::factory()->create(['title' => 'Moved on yesterday', 'percent_complete' => 20, 'progress_recorded_at' => now()->subDay()]);

        $this->get(route('courses.index'))
            ->assertSeeInOrder(['data-current-course', 'Pick up where you left off', 'Moved on yesterday', 'Also on the go', 'Started long ago'], escape: false);
    });

    it('offers the first course waiting when nothing is started', function (): void {
        ReadingListCourse::factory()->create(['title' => 'Top priority', 'important' => 9, 'urgent' => 9]);
        ReadingListCourse::factory()->create(['title' => 'Later', 'important' => 1, 'urgent' => 1]);

        $this->get(route('courses.index'))
            ->assertSeeInOrder(['Ready when you are', 'Top priority', 'Up next', 'Later']);
    });

    it('continues from the lesson you saved rather than the front page', function (): void {
        ReadingListCourse::factory()->create([
            'url' => 'https://example.com/course',
            'resume_url' => 'https://example.com/course/lesson-7',
            'resume_note' => 'Module 3, lesson 7',
            'percent_complete' => 30,
        ]);

        $this->get(route('courses.index'))
            ->assertSee('Continue')
            ->assertSee('href="https://example.com/course/lesson-7"', escape: false)
            ->assertDontSee('href="https://example.com/course"', escape: false)
            ->assertSee('Module 3, lesson 7');
    });

    it('says how long is left of a course in progress', function (): void {
        ReadingListCourse::factory()->create(['estimated_minutes' => 600, 'percent_complete' => 40]);

        $this->get(route('courses.index'))->assertSee('6 h left of 10 h');
    });
});

describe('recording progress', function (): void {
    it('sends the progress to Personal Assistant and keeps where you are up to', function (): void {
        fakeReadingListProgress();
        $course = ReadingListCourse::factory()->create(['reading_list_id' => 42, 'title' => 'Laravel', 'percent_complete' => 10]);

        Livewire::test('pages::courses')
            ->call('editProgress', $course->id)
            ->assertSet('percent', 10)
            ->set('percent', 45)
            ->set('resumeNote', 'Module 4, lesson 2')
            ->set('resumeUrl', 'https://example.com/lesson-42')
            ->call('saveProgress')
            ->assertHasNoErrors()
            ->assertSee('Laravel is now 45% done.');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === readingListEndpoint('/42')
            && $request['percent_complete'] === 45);

        $course->refresh();

        expect($course->percent_complete)->toBe(45)
            ->and($course->resume_note)->toBe('Module 4, lesson 2')
            ->and($course->resume_url)->toBe('https://example.com/lesson-42')
            ->and($course->progress_recorded_at)->not->toBeNull();
    });

    it('moves a course to finished at the done mark', function (): void {
        fakeReadingListProgress();
        $course = ReadingListCourse::factory()->create(['title' => 'Laravel', 'percent_complete' => 80]);

        Livewire::test('pages::courses')
            ->call('editProgress', $course->id)
            ->set('percent', 90)
            ->call('saveProgress')
            ->assertSee('Laravel is finished.');

        expect($course->fresh()->isFinished())->toBeTrue();
    });

    it('saves only where you are up to when the progress has not changed', function (): void {
        Http::fake();
        $course = ReadingListCourse::factory()->create(['percent_complete' => 30]);

        Livewire::test('pages::courses')
            ->call('editProgress', $course->id)
            ->set('resumeNote', 'Chapter 5')
            ->call('saveProgress')
            ->assertSee('Saved where you are up to');

        Http::assertNothingSent();
        expect($course->fresh()->resume_note)->toBe('Chapter 5');
    });

    it('keeps the progress as it was when Personal Assistant does not take it', function (): void {
        fakeReadingListProgress(500);
        config()->set('calm-tube.refresh.retries', 1);
        $course = ReadingListCourse::factory()->create(['percent_complete' => 10]);

        Livewire::test('pages::courses')
            ->call('editProgress', $course->id)
            ->set('percent', 60)
            ->set('resumeNote', 'Lesson 9')
            ->call('saveProgress')
            ->assertSee('Personal Assistant did not take the progress');

        expect($course->fresh()->percent_complete)->toBe(10)
            ->and($course->fresh()->resume_note)->toBe('Lesson 9');
    });

    it('rejects what is not a progress or a web address', function (): void {
        $course = ReadingListCourse::factory()->create();

        Livewire::test('pages::courses')
            ->call('editProgress', $course->id)
            ->set('percent', 100)
            ->set('resumeUrl', 'javascript:alert(1)')
            ->call('saveProgress')
            ->assertHasErrors(['percent', 'resumeUrl']);

        Http::assertNothingSent();
    });
});

it('says when there are no courses', function (): void {
    $this->get(route('courses.index'))->assertSee('No courses in your reading list.');
});

describe('refreshing', function (): void {
    it('updates the courses when asked', function (): void {
        ReadingListCourse::factory()->create(['reading_list_id' => 1, 'title' => 'Old title']);
        fakeReadingList([
            readingListItem(1, 'https://example.com/course', ['title' => 'New title', 'category' => 'Course']),
        ]);

        Livewire::test('pages::courses')
            ->call('refresh')
            ->assertSee('New title')
            ->assertDontSee('Old title')
            ->assertSee('Reading list refreshed.');
    });

    it('shows the courses it has when Personal Assistant is down', function (): void {
        $this->travelTo('2026-10-13 09:00:00');
        Http::fake([
            readingListEndpoint() => Http::sequence()
                ->push([readingListItem(1, 'https://example.com/course', ['title' => 'Kept from last time', 'category' => 'Course'])])
                ->pushFailedConnection()
                ->pushFailedConnection(),
        ]);
        Livewire::test('pages::courses')->call('refresh');

        $this->travel(3)->hours();

        Livewire::test('pages::courses')
            ->call('refresh')
            ->assertSee('Kept from last time')
            ->assertSeeInOrder(['Last updated 3 hours ago', "(couldn't reach Personal Assistant)"]);
    });

    it('explains when Personal Assistant is down and nothing was ever fetched', function (): void {
        fakeReadingListDown();

        Livewire::test('pages::courses')
            ->call('refresh')
            ->assertSee("Couldn't reach Personal Assistant")
            ->assertSee('No courses in your reading list.');
    });

    it('refreshes by itself when the list is more than a day old', function (): void {
        fakeReadingList([]);

        Livewire::test('pages::courses')->call('autoRefresh');

        Http::assertSentCount(1);
    });

    it('shares its refresh with the videos page', function (): void {
        fakeReadingList([]);
        Livewire::test('pages::videos')->call('refresh');

        Livewire::test('pages::courses')->call('autoRefresh');

        Http::assertSentCount(1);
    });
});

it('explains what is missing before Personal Assistant is set up', function (): void {
    config()->set('services.reading_list.url');

    Livewire::test('pages::courses')
        ->assertSee('Personal Assistant is not set up')
        ->assertDontSee('Refresh')
        ->call('autoRefresh');

    Http::assertNothingSent();
});
