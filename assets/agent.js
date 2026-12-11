/* Asiajoly — WebMCP tools for in-browser agents.
 *
 * Registers read-only catalogue tools with navigator.modelContext on page load.
 * The same data drives the visible page, so an agent sees the same names,
 * prices and URLs a person does. Social/agent surfaces stay read-only: nothing
 * here adds to the bag or places an order.
 */
(function () {
  "use strict";

  var ORIGIN = (window.location && /^https?:/.test(window.location.origin))
    ? window.location.origin
    : "https://asiajoly.com";

  function items() {
    var catalogue = window.PRODUCTS || {};
    return Array.isArray(catalogue.items) ? catalogue.items : [];
  }

  function localised(product, field) {
    if (!product) return "";
    var en = product.en || {};
    return en[field] || product[field] || "";
  }

  function price(product) {
    return "$" + Number(product.price || 0).toLocaleString("en-US");
  }

  function productUrl(product) {
    return ORIGIN + "/p-" + product.id + ".html";
  }

  function summary(product) {
    return localised(product, "name") + " — " + price(product) + "\n   "
      + productUrl(product) + "\n   " + localised(product, "tagline");
  }

  function result(text) {
    return {
      content: [{ type: "text", text: String(text) }],
      isError: false
    };
  }

  var tools = [
    {
      name: "search_products",
      description:
        "Search the Asiajoly catalogue of fountains, feeders, bowls and toys. "
        + "Returns matching products with their current USD price and product page URL.",
      inputSchema: {
        type: "object",
        properties: {
          query: {
            type: "string",
            description: "Words to search for, for example 'quiet fountain for two cats'."
          },
          category: {
            type: "string",
            description: "Optional category filter.",
            enum: ["Fountains", "Feeders", "Bowls", "Play", "Care"]
          }
        },
        required: ["query"],
        additionalProperties: false
      },
      annotations: { readOnlyHint: true },
      execute: function (args) {
        var query = String((args && args.query) || "").toLowerCase().trim();
        var category = String((args && args.category) || "").trim();
        var hits = items().filter(function (product) {
          if (category && String(product.category).toLowerCase() !== category.toLowerCase()) {
            return false;
          }
          var haystack = [
            product.id,
            localised(product, "name"),
            localised(product, "tagline"),
            localised(product, "desc"),
            product.line,
            product.category
          ].join(" ").toLowerCase();
          return !query || haystack.indexOf(query) !== -1;
        });
        if (!hits.length && query) {
          var words = query.split(/\s+/);
          hits = items().filter(function (product) {
            if (category && String(product.category).toLowerCase() !== category.toLowerCase()) {
              return false;
            }
            var haystack = (localised(product, "name") + " " + product.line + " "
              + product.category + " " + localised(product, "tagline")).toLowerCase();
            return words.some(function (word) {
              return word.length >= 3 && haystack.indexOf(word) !== -1;
            });
          });
        }
        if (!hits.length) {
          return result("No products matched \"" + query + "\". Browse the catalogue at "
            + ORIGIN + "/shop.html.");
        }
        return result("Found " + hits.length + " product(s):\n\n"
          + hits.map(summary).join("\n\n"));
      }
    },
    {
      name: "get_product",
      description:
        "Get the full description, current USD price, category, line and page URL for one product.",
      inputSchema: {
        type: "object",
        properties: {
          id: {
            type: "string",
            description: "Product id, as used in the page URL (for example spring-01)."
          }
        },
        required: ["id"],
        additionalProperties: false
      },
      annotations: { readOnlyHint: true },
      execute: function (args) {
        var id = String((args && args.id) || "");
        var product = items().filter(function (item) {
          return item.id === id || localised(item, "name").toLowerCase() === id.toLowerCase();
        })[0];
        if (!product) {
          return result("No product with id \"" + id + "\". Try search_products, or browse "
            + ORIGIN + "/shop.html.");
        }
        return result(localised(product, "name") + "\nPrice: " + price(product)
          + " USD\nLine: " + product.line + "\nCategory: " + product.category
          + "\nURL: " + productUrl(product) + "\n\n" + localised(product, "desc"));
      }
    },
    {
      name: "list_prices",
      description: "List every Asiajoly product with its current price in US dollars.",
      inputSchema: { type: "object", properties: {}, additionalProperties: false },
      annotations: { readOnlyHint: true },
      execute: function () {
        var lines = ["Asiajoly price list (USD, preview build):"];
        var line = "";
        items().forEach(function (product) {
          if (product.line !== line) {
            line = product.line;
            lines.push("", line + " —");
          }
          lines.push("  " + localised(product, "name") + ": " + price(product)
            + "  " + productUrl(product));
        });
        lines.push("", "Free shipping over $120. Prices are design targets in a preview build.");
        return result(lines.join("\n"));
      }
    },
    {
      name: "get_shipping_info",
      description:
        "Get shipping thresholds, dispatch times, the 30-day trial, returns steps and warranty position.",
      inputSchema: { type: "object", properties: {}, additionalProperties: false },
      annotations: { readOnlyHint: true },
      execute: function () {
        return result([
          "Shipping: free over $120 in the United States; flat $8 below that.",
          "Dispatch: 1–2 business days. US delivery typically 3–7 business days.",
          "International: Canada, the UK and the EU. Local duties or VAT may apply.",
          "Trial and returns: 30-day trial; contact support and we will arrange a return if your pet does not take to it.",
          "Warranty: against manufacturing defects; the pump and filter are replaceable parts.",
          "Details: " + ORIGIN + "/shipping.html · " + ORIGIN + "/returns.html · "
            + ORIGIN + "/warranty.html"
        ].join("\n"));
      }
    },
    {
      name: "get_contact",
      description: "Get Asiajoly support, wholesale and returns contact details.",
      inputSchema: { type: "object", properties: {}, additionalProperties: false },
      annotations: { readOnlyHint: true },
      execute: function () {
        return result("Support: hello@asiajoly.com\nWholesale: trade@asiajoly.com\n"
          + "Returns: returns@asiajoly.com\nContact page: " + ORIGIN + "/contact.html");
      }
    }
  ];

  function attach(modelContext) {
    tools.forEach(function (tool) {
      try {
        var maybe = modelContext.registerTool(tool);
        if (maybe && typeof maybe.catch === "function") {
          maybe.catch(function () { /* a host may reject duplicate registrations */ });
        }
      } catch (error) {
        /* never break the page because an agent host is missing or strict */
      }
    });
  }

  var nativeContext = navigator.modelContext;

  if (nativeContext && typeof nativeContext.registerTool === "function") {
    attach(nativeContext);
    window.__asiajolyWebMCP = "native";
  } else if (nativeContext && typeof nativeContext.provideContext === "function") {
    try {
      nativeContext.provideContext({ tools: tools });
    } catch (error) { /* ignore */ }
    window.__asiajolyWebMCP = "native-provideContext";
  } else {
    /* Minimal local registry: keeps the page inspectable by in-page agents and
     * test harnesses on browsers that do not ship WebMCP yet. */
    var registered = [];
    var registry = {
      registerTool: function (tool) {
        registered.push(tool);
        return tool;
      },
      unregisterTool: function (name) {
        registered = registered.filter(function (tool) { return tool.name !== name; });
      },
      getTools: function () {
        return registered.slice();
      },
      get tools() {
        return registered.slice();
      },
      provideContext: function (context) {
        (context && context.tools ? context.tools : []).forEach(registry.registerTool);
      }
    };
    try {
      Object.defineProperty(navigator, "modelContext", {
        value: registry,
        configurable: true,
        enumerable: true
      });
    } catch (error) { /* ignore */ }
    attach(registry);
    window.__asiajolyWebMCP = "local-registry";
  }

  window.__asiajolyTools = tools;
})();
