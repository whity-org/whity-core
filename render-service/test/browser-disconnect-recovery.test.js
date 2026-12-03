'use strict';

const EventEmitter = require('node:events');
const { getBrowser, setLauncherForTests, shutdown } = require('../src/renderer');

describe('renderer browser disconnect recovery (#2674)', () => {
  afterEach(async () => {
    await shutdown();
    setLauncherForTests(null);
  });

  test('relaunches a fresh browser after Chromium disconnects unexpectedly', async () => {
    let launches = 0;
    const instances = [];

    setLauncherForTests(async () => {
      launches += 1;
      const fake = new EventEmitter();
      fake.id = launches;
      fake.connected = true;
      fake.close = async () => {
        fake.connected = false;
      };
      instances.push(fake);
      return fake;
    });

    const first = await getBrowser();
    expect(first.id).toBe(1);
    expect(launches).toBe(1);

    // Simulate Chromium crash/disconnect.
    first.connected = false;
    first.emit('disconnected');

    const second = await getBrowser();
    expect(second.id).toBe(2);
    expect(launches).toBe(2);
  });
});
