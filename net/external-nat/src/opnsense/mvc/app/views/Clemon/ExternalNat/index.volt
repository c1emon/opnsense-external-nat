<section class="page-content-main">
    <h2>{{ lang._('External NAT settings') }}</h2>
    <p class="alert alert-info">{{ lang._('Isolated lab preview for OPNsense 26.7 amd64. Enable firewall anchor registration and configure static DNAT grants per address family and protocol at the console. Controller writes require the dedicated write privilege.') }}</p>
    <table class="table table-striped">
        <tbody>
            <tr><th>{{ lang._('Configuration revision') }}</th><td id="enat-revision">—</td></tr>
            <tr><th>{{ lang._('Mapping limit') }}</th><td id="enat-capacity">—</td></tr>
            <tr><th>{{ lang._('Register firewall anchors on reload') }}</th><td id="enat-anchors">—</td></tr>
            <tr><th>{{ lang._('Allow WAN address queries') }}</th><td id="enat-wan">—</td></tr>
        </tbody>
    </table>
    <p id="enat-error" class="alert alert-danger hidden">{{ lang._('Unable to read External NAT settings.') }}</p>
</section>
<script>
    $(function () {
        $.getJSON('/api/external_nat/settings/get').done(function (data) {
            $('#enat-revision').text(data.revision);
            $('#enat-capacity').text(data.capacity);
            $('#enat-anchors').text(data.registerAnchors ? "{{ lang._('Yes') }}" : "{{ lang._('No') }}");
            $('#enat-wan').text(data.readWan ? "{{ lang._('Yes') }}" : "{{ lang._('No') }}");
        }).fail(function () {
            $('#enat-error').removeClass('hidden');
        });
    });
</script>
