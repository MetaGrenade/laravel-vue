<?php

namespace App\Support;

use App\Models\SupportTeam;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\TicketOpened;
use App\Notifications\TicketReplied;
use App\Support\Notifications\SplitDelivery;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;

class SupportTicketNotificationDispatcher
{
    /**
     * @param  callable(string): BaseNotification  $notificationFactory
     * @param  callable(string, User): array<int, string>|null  $channelResolver
     */
    public function dispatch(
        SupportTicket $ticket,
        callable $notificationFactory,
        ?callable $channelResolver = null,
    ): void {
        $ticket->loadMissing([
            'user',
            'assignee.supportTeams.members',
            'team.members',
        ]);

        $mirrorProbe = $notificationFactory('owner');
        if ($mirrorProbe instanceof TicketOpened || $mirrorProbe instanceof TicketReplied) {
            event($mirrorProbe->supportMirrorEvent());
        }

        $recipientCandidates = collect();

        if ($ticket->user) {
            $recipientCandidates->push([
                'audience' => 'owner',
                'user' => $ticket->user,
            ]);
        }

        if ($ticket->assignee) {
            $recipientCandidates->push([
                'audience' => 'agent',
                'user' => $ticket->assignee,
            ]);

            $teamMembers = $ticket->assignee->supportTeams
                ->flatMap(fn (SupportTeam $team) => $team->members)
                ->filter()
                ->map(fn (User $member) => [
                    'audience' => 'team',
                    'user' => $member,
                ]);

            $recipientCandidates = $recipientCandidates->merge($teamMembers);
        }

        if ($ticket->team) {
            $teamMembers = $ticket->team->members
                ->filter()
                ->map(fn (User $member) => [
                    'audience' => 'team',
                    'user' => $member,
                ]);

            $recipientCandidates = $recipientCandidates->merge($teamMembers);
        }

        $audiencePriority = [
            'owner' => 0,
            'agent' => 1,
            'team' => 2,
        ];

        $recipients = $this->onlyAgentsBesidesTheOwner($recipientCandidates->filter(fn (array $candidate) => $candidate['user'] instanceof User))
            ->reduce(function (array $carry, array $candidate) use ($audiencePriority, $ticket) {
                /** @var User $user */
                $user = $candidate['user'];
                $audience = $candidate['audience'];
                $id = (int) $user->id;

                if ($id === 0) {
                    return $carry;
                }

                if (! isset($carry[$id]) || $audiencePriority[$audience] < $audiencePriority[$carry[$id]['audience']]) {
                    $carry[$id] = [
                        'user' => $user,
                        'audience' => (int) $user->id === (int) $ticket->user_id ? 'owner' : $audience,
                    ];
                }

                return $carry;
            }, []);

        collect($recipients)
            ->values()
            ->each(function (array $recipientData) use ($notificationFactory, $channelResolver): void {
                /** @var User $recipient */
                $recipient = $recipientData['user'];
                $audience = $recipientData['audience'];

                if ($audience === 'team' && ! $recipient->wantsSupportTeamNotifications()) {
                    return;
                }

                $preferredChannels = $recipient->preferredNotificationChannelsFor('support', ['database', 'mail', 'push']);
                $channels = $preferredChannels;

                if ($channelResolver) {
                    $resolvedChannels = $channelResolver($audience, $recipient);

                    if ($resolvedChannels !== null) {
                        $channels = array_map(
                            static fn (string $channel) => $channel === 'push' ? 'broadcast' : $channel,
                            $resolvedChannels,
                        );
                        $channels = array_values(array_unique($channels));
                        $channels = array_values(array_intersect($channels, $preferredChannels));
                    }
                }

                if ($channels === []) {
                    return;
                }

                app(SplitDelivery::class)->send(
                    $recipient,
                    $channels,
                    fn (array $part): BaseNotification => $this->notificationWithChannels($notificationFactory($audience), $part),
                );
            });
    }

    /**
     * The ticket's agent and its team's members get an excerpt of every reply and a link into the admin area, so they have to be agents
     * now (SupportAgents), not only to have been when the ticket was given to them: an agent who has since lost the permission, a member
     * the ticket was given to before only agents could be chosen, and a team member who is none of those would otherwise go on being
     * mailed what they can no longer open. The member who wrote to the desk is always told about their own ticket.
     *
     * @param  Collection<int, array{audience: string, user: User}>  $candidates
     * @return Collection<int, array{audience: string, user: User}>
     */
    private function onlyAgentsBesidesTheOwner(Collection $candidates): Collection
    {
        $staff = $candidates->where('audience', '!=', 'owner');

        if ($staff->isEmpty()) {
            return $candidates;
        }

        $agents = SupportAgents::among($staff->map(fn (array $candidate): int => (int) $candidate['user']->id)->unique()->values()->all());

        return $candidates->filter(
            fn (array $candidate): bool => $candidate['audience'] === 'owner' || in_array((int) $candidate['user']->id, $agents, true),
        );
    }

    /**
     * @param  array<int, string>  $channels
     */
    protected function notificationWithChannels(BaseNotification $notification, array $channels): BaseNotification
    {
        if (method_exists($notification, 'withChannels')) {
            return $notification->withChannels($channels);
        }

        if (property_exists($notification, 'channels')) {
            $notification->channels = $channels;
        }

        return $notification;
    }
}
