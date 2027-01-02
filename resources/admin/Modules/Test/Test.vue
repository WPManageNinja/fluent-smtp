<template>
    <!--
        The one screen you are sent to from the bar, so it says what it is like every
        other screen does, and the form is a column rather than a page-wide row: a From
        address and a recipient are short fields, and stretching them to 1300px only
        makes the label further from the value it labels.
    -->
    <div class="fsm_test">
        <div class="fsm_page_head">
            <h1 class="fsm_page_title">{{ $t('Email Test') }}</h1>
        </div>

        <div class="fsm_card fsm_test_card">
            <div class="fsm_card_head">
                <h2>{{ $t('Send Test Email') }}</h2>
            </div>

            <div class="fsm_card_body" v-if="!email_success">
                <div class="fsm_row fsm_row_stacked">
                    <div class="fsm_row_label">
                        <span class="fsm_row_title">{{ $t('From') }}</span>
                        <p>{{ $t('Which address to send from. Leave empty to use the default connection.') }}</p>
                    </div>
                    <div class="fsm_row_control">
                        <el-select autocomplete="off" data-bwignore data-lpignore="true" data-1p-ignore
                                   :aria-label="$t('From')"
                                   :placeholder="$t('Pick an address')" v-model="form.from">
                            <el-option
                                v-for="(emailHash, email) in sender_emails"
                                :key="email" :label="email"
                                :value="email"
                            ></el-option>
                        </el-select>
                    </div>
                </div>

                <div class="fsm_row fsm_row_stacked">
                    <div class="fsm_row_label">
                        <span class="fsm_row_title">{{ $t('Send To') }}</span>
                        <p>{{ $t('__TEST_EMAIL_INST') }}</p>
                    </div>
                    <div class="fsm_row_control">
                        <el-input v-model="form.email" autocomplete="off" data-bwignore
                                  :aria-label="$t('Send To')"
                                  data-lpignore="true" data-1p-ignore name="fluentsmtp_test_to"/>
                    </div>
                </div>

                <!--
                    A switch is on or off; the On and Off labels Element can print either
                    side of it said the same thing twice. The colours went with them - they
                    were hard-coded to a green that appears nowhere else in the app.
                -->
                <div class="fsm_toggle">
                    <div class="fsm_toggle_main">
                        <el-switch v-model="form.isHtml" :aria-label="$t('HTML')"/>
                        <span class="fsm_toggle_title" @click="form.isHtml = !form.isHtml">
                            {{ $t('HTML') }}
                        </span>
                    </div>
                    <div class="fsm_toggle_body">
                        <p>{{ $t('Send the test as HTML. Turn this off to send plain text.') }}</p>
                    </div>
                </div>

                <div class="fsm_row_actions">
                    <el-button
                        type="primary"
                        icon="FsmIconSPromotion"
                        :loading="loading"
                        @click="sendEmail"
                        :disabled="!maybeEnabled"
                    >{{ $t('Send Test Email') }}</el-button>

                    <el-alert
                        v-if="!maybeEnabled"
                        :closable="false"
                        type="warning"
                        show-icon
                        class="fsm_test_blocked"
                    >{{ inactiveMessage }}</el-alert>
                </div>

                <el-alert v-if="debug_info" type="error" :title="debug_info.message" :description="debug_info.hint" show-icon/>
                <el-alert
                    v-if="debug_info && debug_info.sender_notice"
                    :title="debug_info.sender_notice"
                    :closable="false"
                    type="warning"
                    show-icon
                    class="fsm_test_sender_notice"
                />
            </div>

            <div v-else class="fsm_card_body">
                <div class="success_wrapper">
                    <h1><el-icon><FsmIconSuccess /></el-icon></h1>
                    <h3>{{ $t('Test email sent') }}</h3>
                    <p v-if="time_taken_human" class="small-help-text">
                        <el-icon><FsmIconTimer /></el-icon> {{ time_taken_human }}
                    </p>

                    <!-- A pass means little if another connection sent it, so it says so. -->
                    <el-alert
                        v-if="sender_notice"
                        :title="sender_notice"
                        :closable="false"
                        type="warning"
                        show-icon
                        class="fsm_test_sender_notice"
                    />

                    <!--
                        The ceiling this round trip puts on bulk sending. "Why is my
                        campaign slow?" is a support question the test screen can
                        answer: if the campaign runs near these figures, the server's
                        connection to the provider is the limit, not the sender.
                    -->
                    <div v-if="throughput" class="fsm_test_speed">
                        <h4 class="fsm_test_speed_title">{{ $t('Maximum sending speed on this connection') }}</h4>
                        <div class="fsm_test_speed_tiles">
                            <div class="fsm_tile">
                                <span class="fsm_tile_label">{{ $t('Emails per second') }}</span>
                                <span class="fsm_tile_value">{{ throughput.per_second }}</span>
                            </div>
                            <div class="fsm_tile">
                                <span class="fsm_tile_label">{{ $t('Emails per minute') }}</span>
                                <span class="fsm_tile_value">{{ throughput.per_minute }}</span>
                            </div>
                            <div class="fsm_tile">
                                <span class="fsm_tile_label">{{ $t('Emails per hour') }}</span>
                                <span class="fsm_tile_value">{{ throughput.per_hour }}</span>
                            </div>
                        </div>
                    </div>
                    <hr />
                    <div v-if="appVars.require_optin == 'yes'" style="margin-top: 10px;">
                        <email-subscriber />
                    </div>
                    <el-button v-else @click="email_success = false">{{ $t('Send Another Test') }}</el-button>

                    <div v-if="appVars.require_optin != 'yes'" style="margin-top: 50px;">
                        {{ $t('If you have a minute, please ') }} <a target="_blank" href="https://wordpress.org/support/plugin/fluent-smtp/reviews/?filter=5">{{ $t('leave a review for FluentSMTP') }}</a>.
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script type="text/babel">
    import isEmpty from 'lodash/isEmpty'
    import EmailSubscriber from '../../Pieces/_Subscribe';

    export default {
        name: 'EmailTest',
        components: {
            EmailSubscriber
        },
        data() {
            return {
                loading: false,
                debug_info: '',
                form: {
                    from: '',
                    email: '',
                    isHtml: true
                },
                email_success: false,
                time_taken_human: '',
                throughput: null,
                sender_notice: ''
            };
        },
        methods: {
            sendEmail() {
                this.loading = true;
                this.debug_info = '';
                this.time_taken_human = '';
                this.throughput = null;
                this.sender_notice = '';

                this.$post('settings/test', {
                    ...this.form,
                    connection_id: this.sender_emails[this.form.from] || ''
                }).then(res => {
                    this.time_taken_human = res.data.time_taken_human || '';
                    this.throughput = res.data.throughput || null;
                    this.sender_notice = res.data.sender_notice || '';
                    this.$notify.success({
                        title: this.$t('Done'),
                        offset: 19,
                        message: this.time_taken_human
                            ? `${res.data.message} (${this.time_taken_human})`
                            : res.data.message
                    });
                    this.email_success = true;
                }).fail(res => {
                    if (Number(res.status) === 504) {
                        return this.$notify.error({
                            title: this.$t('Error'),
                            offset: 19,
                            message: this.$t('504 Gateway Time-out.')
                        });
                    }

                    /*
                     * A test send is the one screen where a failure is the useful
                     * result, so it has to survive a response that is not JSON - which
                     * is exactly what a PHP fatal inside a mailer produces.
                     */
                    const payload = res && res.responseJSON && res.responseJSON.data;

                    if (!payload) {
                        return this.$notify.error({
                            title: this.$t('Error'),
                            offset: 19,
                            message: this.$errorMessage(res)
                        });
                    }

                    if (payload.email_error) {
                        return this.$notify.error({
                            title: this.$t('Error'),
                            offset: 19,
                            message: payload.email_error
                        });
                    }
                    this.debug_info = payload;
                }).always(() => {
                    this.loading = false;
                });
            }
        },
        computed: {
            active: function() {
                if (this.settings.misc.is_inactive === 'yes') {
                    return false;
                }
                return true;
            },
            inactiveMessage() {
                const msg = this.$t('Add an email connection before sending a test.');

                return msg;
            },
            maybeEnabled() {
                return !isEmpty(this.settings.connections);
            },
            sender_emails() {
                return this.settings.mappings;
            }
        },
        created() {
            this.form.email = this.settings.user_email;
        }
    };
</script>
