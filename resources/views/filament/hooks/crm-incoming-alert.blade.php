@auth
    @if (\App\Support\CrmInbox\CrmIncomingAlerts::showsModals(auth()->user()))
        @persist('crm-incoming-alert')
            @livewire(\App\Livewire\CrmIncomingAlertModal::class)
        @endpersist
        @persist('crm-waiting-alert')
            @livewire(\App\Livewire\CrmWaitingAlertModal::class)
        @endpersist
    @endif
@endauth
