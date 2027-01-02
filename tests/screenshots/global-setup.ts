import { chromium } from "@playwright/test";
import path from "path";

const AUTH_FILE = path.join(__dirname, ".auth", "user.json");

async function globalSetup() {
  if (!process.env.ODR_TEST_SCREENSHOTS_USERNAME || !process.env.ODR_TEST_SCREENSHOTS_PASSWORD) {
    throw new Error(
      "Set ODR_TEST_SCREENSHOTS_USERNAME and ODR_TEST_SCREENSHOTS_PASSWORD (see ~/.config/odr-tests/odr-tests.ini) before running the screenshot tests."
    );
  }
  const browser = await chromium.launch();
  const context = await browser.newContext({ ignoreHTTPSErrors: true });
  const page = await context.newPage();

  // Log in once and save the auth state
  await page.goto("http://odr.io/login");
  await page.waitForSelector('input[placeholder="Username"]');
  await page.fill('input[placeholder="Username"]', process.env.ODR_TEST_SCREENSHOTS_USERNAME!);
  await page.fill('input[placeholder="Password"]', process.env.ODR_TEST_SCREENSHOTS_PASSWORD!);
  await page.click('button:has-text("Log in")');
  await page.waitForLoadState("networkidle");

  // Save signed-in state
  await context.storageState({ path: AUTH_FILE });
  await browser.close();
}

export default globalSetup;
