<section class="page-content-main" id="enat" data-settings="{% if canSettings %}1{% else %}0{% endif %}" data-maintain="{% if canMaintain %}1{% else %}0{% endif %}" data-save="{% if canSave %}1{% else %}0{% endif %}">
    <div class="clearfix">
        {% if canDisable %}
        <button type="button" class="btn btn-danger pull-right" id="en-stop">{{ lang._('Emergency disable') }}</button>
        {% endif %}
        <h2>{{ lang._('External NAT') }}</h2>
    </div>
    {% if section != 'status' %}
        <p id="en-gateway-summary" class="text-muted" role="status"></p>
    {% endif %}
    <div id="en-stop-result" role="alert" style="overflow-wrap:anywhere"></div>
    <ul class="nav nav-tabs">
        <li {% if section == 'status' %}class="active"{% endif %}><a href="/ui/external_nat">{{ lang._('Status') }}</a></li>
        <li {% if section == 'mappings' %}class="active"{% endif %}><a href="/ui/external_nat/index/mappings">{{ lang._('Mappings') }}</a></li>
        {% if canSettings %}
        <li {% if section == 'settings' %}class="active"{% endif %}><a href="/ui/external_nat/index/settings">{{ lang._('Settings') }}</a></li>
        {% endif %}
        {% if canMaintain %}
        <li {% if section == 'maintenance' %}class="active"{% endif %}><a href="/ui/external_nat/index/maintenance">{{ lang._('Maintenance') }}</a></li>
        {% endif %}
    </ul>
    <script src="{{ cache_safe('/ui/js/external_nat/common.js') }}"></script>
    <script src="{{ cache_safe('/ui/js/external_nat/presentation.js') }}"></script>
    <script src="{{ cache_safe('/ui/js/external_nat/protection.js') }}"></script>
    {% if section == 'settings' %}
        {{ partial('Clemon/ExternalNat/settings') }}
        <script src="{{ cache_safe('/ui/js/external_nat/settings-editor.js') }}"></script>
        <script src="{{ cache_safe('/ui/js/external_nat/settings.js') }}"></script>
    {% elseif section == 'mappings' %}
        {{ partial('Clemon/ExternalNat/mappings') }}
        <script src="{{ cache_safe('/ui/js/external_nat/mappings.js') }}"></script>
    {% elseif section == 'maintenance' %}
        {{ partial('Clemon/ExternalNat/setup') }}
        {{ partial('Clemon/ExternalNat/maintenance') }}
        <script src="{{ cache_safe('/ui/js/external_nat/maintenance.js') }}"></script>
        <script src="{{ cache_safe('/ui/js/external_nat/setup.js') }}"></script>
    {% else %}
        {{ partial('Clemon/ExternalNat/status') }}
        <script src="{{ cache_safe('/ui/js/external_nat/status.js') }}"></script>
    {% endif %}
</section>
