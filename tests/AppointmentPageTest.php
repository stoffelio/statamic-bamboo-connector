<?php

namespace Stoffelio\BambooConnector\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

class AppointmentPageTest extends TestCase
{
    private const OPEN = [
        'state' => 'open',
        'party' => 'patient',
        'ticket_id' => 71,
        'team_email' => 'care@medinthailand.com',
        'patient_name' => 'Anna Weber',
        'service' => 'Gastroscopy with sedation',
        'scheduled_at' => '2026-12-18T09:30:00+07:00',
        'timezone' => 'Asia/Bangkok',
        'responses_close_at' => '2026-12-17T09:30:00+07:00',
        'status' => ['patient' => 'pending', 'hospital' => 'accepted', 'reconfirmed' => false],
        'provider' => 'Bumrungrad International',
        'place' => 'Bumrungrad International, Sukhumvit 39 Branch',
        'location' => [
            'title' => 'Bumrungrad International',
            'address' => '33 Sukhumvit Soi 3, Bangkok',
            'address_thai' => null,
            'directions' => 'BTS Nana, exit 3.',
            'google_maps_link' => 'https://maps.app.goo.gl/EXAMPLE',
        ],
    ];

    private function open(array $overrides = []): array
    {
        return array_replace_recursive(self::OPEN, $overrides);
    }

    #[Test]
    public function it_renders_as_a_page_of_the_site()
    {
        Http::fake(['*' => Http::response($this->open())]);

        $this->get('/appointment/482/the-token')->assertOk()->assertSee('Site chrome');
    }

    #[Test]
    public function it_shows_what_was_booked_and_who_it_is_for()
    {
        Http::fake(['*' => Http::response($this->open())]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee('Appointment for Anna Weber')
            ->assertSee('Gastroscopy with sedation')
            ->assertSee('Bumrungrad International')
            ->assertSee('33 Sukhumvit Soi 3, Bangkok')
            ->assertSee('https://maps.app.goo.gl/EXAMPLE', false);
    }

    /**
     * The one page where a timezone mistake costs somebody their appointment: 09:30 in
     * Bangkok is the middle of the night in Europe, and the browser's idea of the time is
     * not the one that matters.
     */
    #[Test]
    public function it_names_the_branch_on_the_hospital_line()
    {
        Http::fake(['*' => Http::response($this->open())]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee('Bumrungrad International, Sukhumvit 39 Branch')
            // The address is still its own line; the branch is not said twice.
            ->assertSee('33 Sukhumvit Soi 3, Bangkok');
    }

    /** An older CRM says nothing about a branch, and the line is the hospital on its own. */
    #[Test]
    public function it_falls_back_to_the_hospital_alone()
    {
        $answer = $this->open();
        unset($answer['place']);

        Http::fake(['*' => Http::response($answer)]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee('Bumrungrad International');
    }

    #[Test]
    public function it_shows_the_time_where_the_appointment_is()
    {
        config()->set('app.timezone', 'Europe/Berlin');

        Http::fake(['*' => Http::response($this->open())]);

        $this->get('/appointment/482/the-token')
            ->assertSee('Friday, 18 December 2026')
            ->assertSee('09:30, Bangkok time');
    }

    #[Test]
    public function it_offers_the_three_answers_while_the_window_is_open()
    {
        Http::fake(['*' => Http::response($this->open())]);

        $this->get('/appointment/482/the-token')
            ->assertSee('Confirm this appointment')
            ->assertSee('Ask for another date')
            ->assertSee('Cancel this appointment');
    }

    /**
     * Once it is confirmed there is nothing left to answer, so the page stops asking and
     * leaves the email as the way to change anything.
     */
    #[Test]
    public function it_stops_offering_answers_once_it_is_confirmed()
    {
        Http::fake(['*' => Http::response($this->open(['status' => ['patient' => 'accepted']]))]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee('Confirmed by you')
            ->assertSee('Email our team')
            ->assertDontSee('Confirm this appointment')
            ->assertDontSee('Ask for another date')
            ->assertDontSee('Cancel this appointment');
    }

    /**
     * The CRM files a reply against its ticket by the tag in the subject, so a question
     * asked from this page has to carry one or it arrives as a new conversation.
     */
    #[Test]
    public function it_writes_to_the_team_on_the_same_ticket()
    {
        Http::fake(['*' => Http::response($this->open())]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee('mailto:care@medinthailand.com?subject=Question%20about%20my%20appointment%20%5BT%2371%5D', false);
    }

    #[Test]
    public function it_leaves_the_subject_plain_when_there_is_no_ticket_to_tag()
    {
        Http::fake(['*' => Http::response(array_diff_key($this->open(), ['ticket_id' => null]))]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee('subject=Question%20about%20my%20appointment"', false);
    }

    #[Test]
    public function it_sends_a_confirmation_to_the_crm()
    {
        Http::fake(['*' => Http::response($this->open(['status' => ['patient' => 'accepted']]))]);

        $this->post('/appointment/482/the-token', ['action' => 'confirm'])
            ->assertOk()
            ->assertSee('that is confirmed');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/api/appointments/482/the-token')
            && $request['action'] === 'confirm');
    }

    #[Test]
    public function it_sends_the_date_a_patient_would_prefer()
    {
        Http::fake(['*' => Http::response($this->open(['status' => ['patient' => 'move_requested']]))]);

        $this->post('/appointment/482/the-token', [
            'action' => 'move',
            'preferred_date' => '2027-01-14',
            'preferred_time' => 'Afternoon',
            'note' => 'Flying in a day later.',
        ])->assertOk();

        Http::assertSent(fn (Request $request) => $request['action'] === 'move'
            && $request['preferred_date'] === '2027-01-14'
            && $request['preferred_time'] === 'Afternoon'
            && $request['note'] === 'Flying in a day later.');
    }

    /**
     * A bare cancellation tells the team nothing they can act on, so the page will not
     * send one — and says so without a round trip.
     */
    #[Test]
    public function it_will_not_cancel_without_a_reason()
    {
        Http::fake(['*' => Http::response($this->open())]);

        $this->post('/appointment/482/the-token', ['action' => 'cancel', 'note' => '  '])
            ->assertStatus(422)
            ->assertSee('Please tell us why');

        // The page re-reads the appointment to redraw itself, but nothing was cancelled.
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    #[Test]
    public function it_sends_a_cancellation_that_has_one()
    {
        Http::fake(['*' => Http::response($this->open(['status' => ['patient' => 'declined']]))]);

        $this->post('/appointment/482/the-token', ['action' => 'cancel', 'note' => 'Changed my mind about travelling.'])
            ->assertOk()
            ->assertSee('we have cancelled this');

        Http::assertSent(fn (Request $request) => $request['action'] === 'cancel'
            && $request['note'] === 'Changed my mind about travelling.');
    }

    #[Test]
    public function it_still_shows_the_details_once_answering_has_closed()
    {
        Http::fake(['*' => Http::response($this->open(['state' => 'closed']))]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee('Gastroscopy with sedation')
            ->assertSee('too close now to change here')
            ->assertDontSee('Confirm this appointment');
    }

    #[Test]
    public function it_says_so_when_the_crm_refuses_a_late_answer()
    {
        Http::fake(['*' => Http::response($this->open(['state' => 'closed']), 422)]);

        $this->post('/appointment/482/the-token', ['action' => 'confirm'])
            ->assertStatus(422)
            ->assertSee('too close now to change here');
    }

    #[Test]
    public function it_shows_the_hospital_its_own_wording()
    {
        Http::fake(['*' => Http::response($this->open([
            'party' => 'provider',
            'status' => ['hospital' => 'pending'],
        ]))]);

        $this->get('/appointment/482/the-token')
            ->assertOk()
            ->assertSee("Waiting for the hospital's confirmation", false);
    }

    #[Test]
    public function it_says_nothing_about_an_unknown_link()
    {
        Http::fake(['*' => Http::response(['state' => 'unknown'], 404)]);

        $this->get('/appointment/482/the-token')
            ->assertNotFound()
            ->assertSee('We cannot find that appointment')
            ->assertDontSee('Anna Weber');
    }

    #[Test]
    public function it_keeps_the_token_out_of_the_referer_and_the_index()
    {
        Http::fake(['*' => Http::response($this->open())]);

        $this->get('/appointment/482/the-token')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    #[Test]
    public function it_survives_the_crm_being_unreachable()
    {
        Http::fake(['*' => Http::response('', 500)]);

        $this->get('/appointment/482/the-token')->assertNotFound();
    }
}
