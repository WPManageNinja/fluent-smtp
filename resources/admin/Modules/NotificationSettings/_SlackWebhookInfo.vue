<template>
    <div>
        <div class="fss_alert_info">
            <p class="fss_alert_info__description">
            {{$t('__SLACK_NOTIFICATION_ENABLED')}}
        </p>
        <!-- Slack only names the workspace when it was connected through the bot. -->
        <p v-if="notification_settings.slack.slack_team" class="fss_alert_info__details">{{ $t('Slack channel: ') }}@{{ notification_settings.slack.slack_team }}</p>
        <channel-actions
            :channel_key="'slack'"
            :channel_title="channel_config.title || 'Slack'"
        />
        </div>
    </div>
</template>

<script type="text/babel">
import ChannelActions from './_ChannelActions.vue';

export default {
    name: 'SlackWebhookInfo',
    components: { ChannelActions },
    props: {
        notification_settings: {
            type: Object,
            default: () => {
                return {}
            }
        },
        channel_config: {
            type: Object,
            default: () => ({})
        }
    },
}
</script>
