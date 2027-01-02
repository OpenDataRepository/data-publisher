/**
 * For use in Selenium IDE.
 *
 * To use, open Selenium IDE, then select "Options..." from the Options menu.
 * In the "Selenium IDE Extensions" field, browse to this file's location, then restart the IDE.
 */
var manager = new RollupManager();

/**
 * odr_login
 *
 * Logs the specified user into ODR for testing purposes.
 */
manager.addRollupRule({
    name: 'odr_login',
    description: 'Logs the specified user into ODR for testing purposes',
    args: [],
    commandMatchers: [],

    getExpandedCommands: function(args) {
        var commands = [];

        var username = (typeof process !== 'undefined' && process.env.ODR_TEST_SELENIUM_USERNAME) || '';
        var password = (typeof process !== 'undefined' && process.env.ODR_TEST_SELENIUM_PASSWORD) || '';
        if (!username || !password)
            throw new Error('Set ODR_TEST_SELENIUM_USERNAME and ODR_TEST_SELENIUM_PASSWORD before using these Selenium rules.');

        commands.push({
            command: 'open',
            target: '/admin'
        });

        commands.push({
            command: 'type',
            target: 'id=username',
            value: username
        });

        commands.push({
            command: 'type',
            target: 'id=password',
            value: password
        });

        commands.push({
            command: 'clickAndWait',
            target: 'id=_submit'
        });

        return commands;
    }
});

/**
 * odr_logout
 *
 * Immediately navigates to the logout page
 */
manager.addRollupRule({
    name: 'odr_logout',
    description: 'Logs the current user out of ODR',
    args: [],
    commandMatchers: [],

    getExpandedCommands: function(args) {
        var commands = [];

        commands.push({
            command: 'open',
            target: '/logout'
        });

        return commands;
    }
});

