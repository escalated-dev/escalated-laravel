<?php

namespace Escalated\Laravel\Http\Controllers\Admin;

use Escalated\Laravel\Contracts\EscalatedUiRenderer;
use Escalated\Laravel\Escalated;
use Escalated\Laravel\Http\Controllers\Concerns\GuardsNewsletterSending;
use Escalated\Laravel\Models\Contact;
use Escalated\Laravel\Models\Newsletter\NewsletterList;
use Escalated\Laravel\Models\Newsletter\NewsletterListMember;
use Escalated\Laravel\Services\Newsletter\ContactSegmentResolver;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class NewsletterListController extends Controller
{
    use GuardsNewsletterSending;

    public function __construct(protected EscalatedUiRenderer $ui) {}

    public function index(): mixed
    {
        $lists = NewsletterList::query()
            ->withCount('members as member_count')
            ->get()
            ->map(function ($l) {
                $l->opted_out_count = Escalated::query(Escalated::table('newsletter_list_members'))
                    ->join(Escalated::table('contacts'), Escalated::table('contacts').'.id', '=', Escalated::table('newsletter_list_members').'.contact_id')
                    ->where('list_id', $l->id)
                    ->whereNotNull('marketing_opt_out_at')
                    ->count();

                return $l;
            });

        return $this->ui->render('Escalated/Admin/Newsletters/Lists/Index', compact('lists'));
    }

    public function create(): mixed
    {
        return $this->ui->render('Escalated/Admin/Newsletters/Lists/Create', []);
    }

    public function store(Request $request): mixed
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'kind' => 'required|in:static,dynamic',
            'filter_json' => 'nullable|array',
        ]);
        $list = NewsletterList::create($data + ['created_by' => Auth::id()]);

        return redirect("/admin/newsletters/lists/{$list->id}");
    }

    public function show(NewsletterList $list, ContactSegmentResolver $segments): mixed
    {
        $members = $list->members()->with('contact:id,name,email')->paginate(100);
        $matchCount = $list->kind === 'dynamic' ? $segments->countMatches($list->filter_json ?? ['rules' => []]) : 0;
        $list->member_count = $list->members()->count();
        $list->opted_out_count = Escalated::query(Escalated::table('newsletter_list_members'))
            ->join(Escalated::table('contacts'), Escalated::table('contacts').'.id', '=', Escalated::table('newsletter_list_members').'.contact_id')
            ->where('list_id', $list->id)
            ->whereNotNull('marketing_opt_out_at')
            ->count();

        return $this->ui->render('Escalated/Admin/Newsletters/Lists/Show', compact('list', 'members', 'matchCount'));
    }

    public function update(NewsletterList $list, Request $request): mixed
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'filter_json' => 'nullable|array',
        ]);
        array_key_exists('filter_json', $data)
            ? $this->changeList($list, fn (NewsletterList $list) => $list->update($data))
            : $list->update($data);

        return redirect("/admin/newsletters/lists/{$list->id}");
    }

    public function destroy(NewsletterList $list): mixed
    {
        $this->changeList($list, fn (NewsletterList $list) => $list->delete());

        return redirect('/admin/newsletters/lists');
    }

    public function addMember(NewsletterList $list, Request $request): mixed
    {
        abort_unless($list->kind === 'static', 422, 'Dynamic lists are filter-driven');
        $data = $request->validate(['contact_id' => ['required', 'integer', Rule::exists(Contact::class, 'id')]]);
        $this->changeList($list, fn () => NewsletterListMember::firstOrCreate(
            ['list_id' => $list->id, 'contact_id' => $data['contact_id']],
            ['added_by' => Auth::id()],
        ));

        return redirect("/admin/newsletters/lists/{$list->id}");
    }

    public function removeMember(NewsletterList $list, int $contactId): mixed
    {
        abort_unless($list->kind === 'static', 422, 'Dynamic lists are filter-driven');
        $this->changeList($list, fn () => NewsletterListMember::where(['list_id' => $list->id, 'contact_id' => $contactId])->delete());

        return redirect("/admin/newsletters/lists/{$list->id}");
    }

    public function importCsv(NewsletterList $list, Request $request): mixed
    {
        abort_unless($list->kind === 'static', 422);
        $request->validate(['file' => 'required|file|mimes:csv,txt']);
        $handle = fopen($request->file('file')->getRealPath(), 'r');
        // One transaction, so nobody schedules or sends to half a list.
        $imported = $this->changeList($list, function () use ($list, $handle) {
            rewind($handle); // it may be a retry
            $imported = 0;
            $emails = [];
            while (($row = fgetcsv($handle)) !== false) {
                if ($email = filter_var(trim($row[0] ?? ''), FILTER_VALIDATE_EMAIL)) {
                    $imported++;
                    $emails[strtolower($email)] = true;
                }
                if (count($emails) === 20000) {
                    $this->addAddresses($list, $emails);
                    $emails = [];
                }
            }
            $this->addAddresses($list, $emails);

            return $imported;
        });
        fclose($handle);

        return redirect("/admin/newsletters/lists/{$list->id}")->with('status', "Imported {$imported} contacts");
    }

    /** @param  array<string, true>  $emails  by address in lower case */
    private function addAddresses(NewsletterList $list, array $emails): void
    {
        if ($emails === []) {
            return;
        }

        // Contacts stored before addresses were put in lower case. Read for
        // many addresses at once: no index serves a lookup that ignores
        // the letter case.
        $mixedCase = Contact::whereRaw('email <> LOWER(email)')->select(['id', 'email'])->lazyById(1000)
            ->map(fn (Contact $contact) => $contact->email)
            ->filter(fn (string $email) => isset($emails[strtolower($email)]))
            ->collect()
            ->groupBy(fn (string $email) => strtolower($email));
        foreach (array_chunk(array_map(strval(...), array_keys($emails)), 500) as $batch) {
            $this->addByEmail($list, $batch, $mixedCase);
        }
    }

    /**
     * @param  list<string>  $emails  in lower case
     * @param  Collection<string, Collection<int, string>>  $mixedCase  addresses as stored, by their lower case
     */
    private function addByEmail(NewsletterList $list, array $emails, Collection $mixedCase): void
    {
        // An older contact may be stored in another letter case, or several may
        // share an address that way. One that opted out wins, so an import
        // never mails around it; then one already on the list, so nobody is
        // mailed twice; then the oldest.
        $found = collect([...$emails, ...$mixedCase->only($emails)->flatten()])->chunk(500)
            ->flatMap(fn ($stored) => Contact::whereIn('email', $stored->values()->all())->get(['id', 'email', 'marketing_opt_out_at']))
            ->unique('id')->sortBy('id')->values();
        $members = NewsletterListMember::where('list_id', $list->id)
            ->whereIn('contact_id', $found->pluck('id'))->pluck('contact_id')->flip();
        $contacts = $found
            ->groupBy(fn (Contact $contact) => strtolower($contact->email))
            ->map(fn ($same) => $same->first(fn ($contact) => $contact->marketing_opt_out_at !== null)
                ?? $same->first(fn ($contact) => $members->has($contact->id))
                ?? $same->first());

        // Whoever shares an opted-out address leaves the list with it.
        $optedOut = $found->filter(fn (Contact $contact) => $contacts[strtolower($contact->email)]->marketing_opt_out_at !== null
            && ! $contact->is($contacts[strtolower($contact->email)]) && $members->has($contact->id));
        NewsletterListMember::where('list_id', $list->id)->whereIn('contact_id', $optedOut->pluck('id'))->delete();

        foreach ($emails as $email) {
            $contact = $contacts->get($email) ?? Contact::findOrCreateByEmail($email);
            NewsletterListMember::firstOrCreate(
                ['list_id' => $list->id, 'contact_id' => $contact->id],
                ['added_by' => Auth::id()],
            );
        }
    }
}
