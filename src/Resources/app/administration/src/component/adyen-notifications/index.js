/*
 *                       ######
 *                       ######
 * ############    ####( ######  #####. ######  ############   ############
 * #############  #####( ######  #####. ######  #############  #############
 *        ######  #####( ######  #####. ######  #####  ######  #####  ######
 * ###### ######  #####( ######  #####. ######  #####  #####   #####  ######
 * ###### ######  #####( ######  #####. ######  #####          #####  ######
 * #############  #############  #############  #############  #####  ######
 *  ############   ############  #############   ############  #####  ######
 *                                      ######
 *                               #############
 *                               ############
 *
 * Adyen plugin for Shopware 6
 *
 * Copyright (c) 2021 Adyen B.V.
 * This file is open source and available under the MIT license.
 * See the LICENSE file for more info.
 *
 */

const { Component, Mixin } = Shopware;
import template from './adyen-notifications.html.twig';


Component.register('adyen-notifications', {
    template,

    inject: ['adyenService', 'acl'],

    mixins: [
        Mixin.getByName('notification')
    ],

    props: {
        order: {
            type: Object,
            required: true
        },
    },

    data() {
        return {
            notifications: [],
            columns: [
                { property: 'pspReference', label: this.$tc('adyen.columnHeaders.pspReference') },
                { property: 'eventCode', label: this.$tc('adyen.columnHeaders.event') },
                { property: 'success', label: this.$tc('adyen.columnHeaders.success') },
                { property: 'amount', label: this.$tc('adyen.columnHeaders.amount') },
                { property: 'status', label: this.$tc('adyen.columnHeaders.status') },
                { property: 'createdAt', label: this.$tc('adyen.columnHeaders.created') },
                { property: 'updatedAt', label: this.$tc('adyen.columnHeaders.updated') },
                { property: 'errorCount', label: this.$tc('adyen.columnHeaders.errorCount') },
                { property: 'errorMessage', label: this.$tc('adyen.columnHeaders.errorMessage') },
            ],
            showWidget: false,
        }
    },

    computed: {
        // The reschedule route requires order.editor, so users without it cannot reprocess a notification.
        canEditOrder() {
            return this.acl.can('order.editor');
        },
    },

    watch: {
        'order.id': {
            immediate: false,
            handler(newOrderId) {
                this.showWidget = false;
                this.notifications = [];

                this.adyenService.isAdyenOrder(this.order).then((isAdyen) => {
                    this.showWidget = isAdyen;
                    if (isAdyen) {
                        this.fetchNotifications();
                    }
                });
            }
        }
    },

    methods: {
        fetchNotifications() {
            this.adyenService.fetchNotifications(this.order.id).then((res) => {
                this.notifications = res;
            });
        },

        onReschedule(item) {
            if (!this.canEditOrder) {
                return;
            }

            this.adyenService.rescheduleNotification(item.notificationId).then((response) => {
                this.createNotificationSuccess({
                    title: this.$tc('adyen.reprocessNotification'),
                    message: this.$tc('adyen.notificationRescheduleSuccess')
                });

                this.fetchNotifications();
            });
        }
    },

    async beforeMount() {
        this.showWidget = await this.adyenService.isAdyenOrder(this.order);
        if (this.showWidget) {
            this.fetchNotifications();
        }
    }
})
