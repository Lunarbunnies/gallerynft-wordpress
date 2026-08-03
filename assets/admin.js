(function () {
  const FACTORY_ABI = [
    "function createCollection(string name,string symbol) returns (address collection)",
    "event CollectionCreated(address indexed collection,address indexed creator,string name,string symbol)",
  ];
  const GALLERY_ABI = [
    "function createGallery(string title,string description) returns (uint256 galleryId)",
    "function addItem(uint256 galleryId,bytes packedRef,uint32 displayOrder,string label,string note) returns (bytes32 itemKey)",
    "function updateItemFields(uint256 galleryId,bytes32 itemKey,uint32 displayOrder,string label,string note)",
    "function removeItem(uint256 galleryId,bytes32 itemKey)",
    "function notifyMetadataUpdate(uint256 galleryId)",
    "event GalleryCreated(uint256 indexed galleryId,address indexed owner)",
  ];

  const $ = (id) => document.getElementById(id);
  const status = $("gallerynft-wallet-status");
  const actionStatus = $("gallerynft-wallet-action-status");

  function setStatus(message) {
    if (actionStatus) actionStatus.textContent = message;
  }

  async function getEthers() {
    if (window.ethers && (window.ethers.BrowserProvider || (window.ethers.providers && window.ethers.providers.Web3Provider))) {
      return window.ethers;
    }
    await new Promise((resolve, reject) => {
      const script = document.createElement("script");
      script.src = "https://cdn.jsdelivr.net/npm/ethers@6.16.0/dist/ethers.umd.min.js";
      script.onload = resolve;
      script.onerror = reject;
      document.head.appendChild(script);
    });
    return window.ethers;
  }

  async function signer() {
    if (!window.ethereum) throw new Error("No browser wallet found");
    const ethers = await getEthers();
    const provider = ethers.BrowserProvider
      ? new ethers.BrowserProvider(window.ethereum)
      : new ethers.providers.Web3Provider(window.ethereum);
    if (provider.send) {
      await provider.send("eth_requestAccounts", []);
    } else {
      await window.ethereum.request({ method: "eth_requestAccounts" });
    }
    const network = await provider.getNetwork();
    const expected = BigInt((GalleryNFTAdmin.settings && GalleryNFTAdmin.settings.chain_id) || "11155111");
    if (BigInt(network.chainId) !== expected) {
      throw new Error(`Switch wallet to chain ${expected.toString()}`);
    }
    return provider.getSigner();
  }

  function hexBytes(bytes) {
    return `0x${Array.from(bytes).map((b) => b.toString(16).padStart(2, "0")).join("")}`;
  }

  function writeUint64(out, offset, value) {
    let v = BigInt(value);
    for (let i = 7; i >= 0; i -= 1) {
      out[offset + i] = Number(v & 0xffn);
      v >>= 8n;
    }
  }

  function writeUint96(out, offset, value) {
    let v = BigInt(value);
    for (let i = 11; i >= 0; i -= 1) {
      out[offset + i] = Number(v & 0xffn);
      v >>= 8n;
    }
  }

  function bytesEqual(a, b) {
    if (a.length !== b.length) return false;
    for (let i = 0; i < a.length; i += 1) {
      if (a[i] !== b[i]) return false;
    }
    return true;
  }

  async function sha256(bytes) {
    return new Uint8Array(await window.crypto.subtle.digest("SHA-256", bytes));
  }

  function hexToBytes(hex) {
    const value = hex.startsWith("0x") ? hex.slice(2) : hex;
    if (!/^[0-9a-fA-F]+$/.test(value) || value.length % 2 !== 0) throw new Error("Invalid hex");
    return Uint8Array.from(value.match(/.{2}/g).map((part) => parseInt(part, 16)));
  }

  function base58ToBytes(value) {
    const alphabet = "123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz";
    let n = 0n;
    for (const char of value) {
      const index = alphabet.indexOf(char);
      if (index < 0) throw new Error("Invalid base58 character");
      n = n * 58n + BigInt(index);
    }

    const bytes = [];
    while (n > 0n) {
      bytes.unshift(Number(n & 0xffn));
      n >>= 8n;
    }
    for (const char of value) {
      if (char !== "1") break;
      bytes.unshift(0);
    }
    return Uint8Array.from(bytes);
  }

  async function kt1ToHashBytes20(address) {
    const decoded = base58ToBytes(address.trim());
    if (decoded.length !== 27) throw new Error("Invalid KT1 address length");
    const body = decoded.slice(0, -4);
    const checksum = decoded.slice(-4);
    const digest = await sha256(await sha256(body));
    if (!bytesEqual(checksum, digest.slice(0, 4))) throw new Error("Invalid KT1 checksum");
    const prefix = body.slice(0, 3);
    if (!bytesEqual(prefix, Uint8Array.from([2, 90, 121]))) throw new Error("Invalid KT1 prefix");
    return body.slice(3);
  }

  function encodeEvmPackedRef(chainId, contractAddress, tokenId) {
    const out = new Uint8Array(41);
    out[0] = 0;
    writeUint64(out, 1, chainId);
    const contractBytes = hexToBytes(contractAddress);
    if (contractBytes.length !== 20) throw new Error("EVM contract must be 20 bytes");
    out.set(contractBytes, 9);
    writeUint96(out, 29, tokenId);
    return hexBytes(out);
  }

  async function encodeTezosPackedRef(contractAddress, tokenId, tezosNet) {
    const out = new Uint8Array(30);
    out[0] = 1;
    out[1] = Number(tezosNet) & 0xff;
    out.set(await kt1ToHashBytes20(contractAddress), 2);
    writeUint64(out, 22, tokenId);
    return hexBytes(out);
  }

  function parseItemUrl(input) {
    let url;
    try {
      url = new URL(input.trim());
    } catch (_) {
      return null;
    }

    const host = url.hostname.toLowerCase();
    const parts = url.pathname.split("/").filter(Boolean);

    if (host.includes("objkt.com")) {
      if (parts[0] !== "tokens" || parts.length < 3) return null;
      return {
        kind: "tezos",
        chainId: "tezos",
        contractAddress: parts[1],
        tokenId: parts[2],
        needsObjktResolve: !parts[1].startsWith("KT1"),
      };
    }

    if (!host.includes("opensea.io")) return null;
    const chainMap = {
      ethereum: "1",
      sepolia: "11155111",
      base: "8453",
      polygon: "137",
      matic: "137",
      abstract: "2741",
    };

    if (parts[0] === "item" && parts.length >= 4) {
      const chainId = chainMap[parts[1].toLowerCase()];
      if (!chainId) return null;
      return {
        kind: "evm",
        chainId,
        contractAddress: parts[2],
        tokenId: parts[3],
      };
    }

    if (parts[0] === "assets" && parts.length >= 4) {
      const chainId = chainMap[parts[1].toLowerCase()] || "1";
      return {
        kind: "evm",
        chainId,
        contractAddress: parts[2],
        tokenId: parts[3],
      };
    }

    return null;
  }

  async function resolveObjktSlug(slug, tokenId) {
    const body = new URLSearchParams();
    body.set("action", "gallerynft_resolve_objkt");
    body.set("nonce", GalleryNFTAdmin.nonce);
    body.set("slug", slug);
    body.set("token_id", tokenId);
    const response = await fetch(GalleryNFTAdmin.ajaxUrl, {
      method: "POST",
      headers: { "Content-Type": "application/x-www-form-urlencoded" },
      body,
    });
    const data = await response.json();
    if (!data.success) throw new Error((data.data && data.data.message) || "Could not resolve objkt URL");
    return data.data;
  }

  async function saveReference(contract, tokenId, label) {
    const body = new URLSearchParams();
    body.set("action", "gallerynft_save_reference");
    body.set("nonce", GalleryNFTAdmin.nonce);
    body.set("reference_id", `gallery_${contract.slice(2, 8)}_${tokenId}`.toLowerCase());
    body.set("label", label || `Gallery #${tokenId}`);
    body.set("contract", contract);
    body.set("token_id", String(tokenId));
    body.set("layout", "bootstrap");
    const response = await fetch(GalleryNFTAdmin.ajaxUrl, {
      method: "POST",
      headers: { "Content-Type": "application/x-www-form-urlencoded" },
      body,
    });
    const data = await response.json();
    if (!data.success) throw new Error((data.data && data.data.message) || "Could not save reference");
    return data.data;
  }

  async function saveDefaultContract(contract) {
    const body = new URLSearchParams();
    body.set("action", "gallerynft_save_default_contract");
    body.set("nonce", GalleryNFTAdmin.nonce);
    body.set("contract", contract);
    const response = await fetch(GalleryNFTAdmin.ajaxUrl, {
      method: "POST",
      headers: { "Content-Type": "application/x-www-form-urlencoded" },
      body,
    });
    const data = await response.json();
    if (!data.success) throw new Error((data.data && data.data.message) || "Could not save default contract");
    return data.data;
  }

  async function clearPluginCache() {
    const body = new URLSearchParams();
    body.set("action", "gallerynft_clear_cache");
    body.set("nonce", GalleryNFTAdmin.nonce);
    const response = await fetch(GalleryNFTAdmin.ajaxUrl, {
      method: "POST",
      headers: { "Content-Type": "application/x-www-form-urlencoded" },
      body,
    });
    const data = await response.json();
    if (!data.success) throw new Error((data.data && data.data.message) || "Could not clear cache");
    return data.data;
  }

  async function galleryContractAt(address) {
    const ethers = await getEthers();
    const s = await signer();
    return new ethers.Contract(address, GALLERY_ABI, s);
  }

  const connect = $("gallerynft-connect-wallet");
  if (connect && status) {
    connect.addEventListener("click", async () => {
      try {
        const s = await signer();
        const address = await s.getAddress();
        status.textContent = `${address.slice(0, 6)}...${address.slice(-4)}`;
      } catch (error) {
        status.textContent = error && error.message ? error.message : "Wallet connection failed";
      }
    });
  }

  const createCollection = $("gallerynft-create-collection");
  if (createCollection) {
    createCollection.addEventListener("click", async () => {
      try {
        setStatus("Creating Gallery Collection...");
        const factory = (GalleryNFTAdmin.settings && GalleryNFTAdmin.settings.factory_address) || "";
        if (!factory) throw new Error("Set factory address first");
        const ethers = await getEthers();
        const s = await signer();
        const contract = new ethers.Contract(factory, FACTORY_ABI, s);
        const tx = await contract.createCollection($("gallerynft-create-collection-name").value, $("gallerynft-create-collection-symbol").value);
        const receipt = await tx.wait();
        const parsed = receipt.logs.map((log) => {
          try { return contract.interface.parseLog(log); } catch (_) { return null; }
        }).find((log) => log && log.name === "CollectionCreated");
        const collection = parsed ? parsed.args.collection : "";
        if ($("gallerynft-gallery-contract")) $("gallerynft-gallery-contract").value = collection;
        if ($("gallerynft-item-contract")) $("gallerynft-item-contract").value = collection;
        if (collection) {
          await saveDefaultContract(collection);
          GalleryNFTAdmin.settings.default_contract = collection;
        }
        setStatus(`Created Gallery Collection ${collection}. Saved as default collection.`);
      } catch (error) {
        setStatus(error && error.message ? error.message : "Create Gallery Collection failed");
      }
    });
  }

  const createGallery = $("gallerynft-create-gallery");
  if (createGallery) {
    createGallery.addEventListener("click", async () => {
      try {
        setStatus("Creating Gallery...");
        const ethers = await getEthers();
        const s = await signer();
        const galleryContract = $("gallerynft-gallery-contract").value;
        const contract = new ethers.Contract(galleryContract, GALLERY_ABI, s);
        const tx = await contract.createGallery($("gallerynft-gallery-title").value, $("gallerynft-gallery-description").value);
        const receipt = await tx.wait();
        const parsed = receipt.logs.map((log) => {
          try { return contract.interface.parseLog(log); } catch (_) { return null; }
        }).find((log) => log && log.name === "GalleryCreated");
        const galleryId = parsed ? parsed.args.galleryId.toString() : "";
        if ($("gallerynft-item-gallery-id")) $("gallerynft-item-gallery-id").value = galleryId;
        const saved = await saveReference(galleryContract, galleryId, $("gallerynft-gallery-title").value);
        setStatus(`Created Gallery #${galleryId}. Shortcode: ${saved.shortcode}`);
      } catch (error) {
        setStatus(error && error.message ? error.message : "Create Gallery failed");
      }
    });
  }

  const addItem = $("gallerynft-add-item");
  const autofillItem = $("gallerynft-autofill-item");
  if (autofillItem) {
    autofillItem.addEventListener("click", async () => {
      try {
        let parsed = parseItemUrl($("gallerynft-item-url").value);
        if (!parsed) throw new Error("Could not parse OpenSea or objkt URL");
        if (parsed.kind === "tezos" && parsed.needsObjktResolve) {
          setStatus("Resolving objkt collection slug...");
          const resolved = await resolveObjktSlug(parsed.contractAddress, parsed.tokenId);
          parsed = {
            ...parsed,
            contractAddress: resolved.contract,
            tokenId: resolved.token_id || parsed.tokenId,
          };
        }
        $("gallerynft-item-kind").value = parsed.kind;
        if (parsed.kind === "evm") {
          $("gallerynft-item-chain-id").value = parsed.chainId;
        }
        $("gallerynft-item-nft-contract").value = parsed.contractAddress;
        $("gallerynft-item-token-id").value = parsed.tokenId;
        setStatus(`Autofilled ${parsed.kind === "tezos" ? "Tezos" : `EVM chain ${parsed.chainId}`} reference.`);
      } catch (error) {
        setStatus(error && error.message ? error.message : "Autofill failed");
      }
    });
  }

  if (addItem) {
    addItem.addEventListener("click", async () => {
      try {
        setStatus("Adding item...");
        const kind = $("gallerynft-item-kind").value;
        const ethers = await getEthers();
        const s = await signer();
        const galleryContract = $("gallerynft-item-contract").value;
        const contract = new ethers.Contract(galleryContract, GALLERY_ABI, s);
        const packedRef = kind === "tezos"
          ? await encodeTezosPackedRef($("gallerynft-item-nft-contract").value, $("gallerynft-item-token-id").value, 1)
          : encodeEvmPackedRef(
              $("gallerynft-item-chain-id").value,
              $("gallerynft-item-nft-contract").value,
              $("gallerynft-item-token-id").value
            );
        const tx = await contract.addItem(
          $("gallerynft-item-gallery-id").value,
          packedRef,
          $("gallerynft-item-display-order").value || "0",
          $("gallerynft-item-label").value,
          $("gallerynft-item-note").value
        );
        await tx.wait();
        await clearPluginCache();
        setStatus("Item added. Cache cleared; reload to see it in the editor.");
      } catch (error) {
        setStatus(error && error.message ? error.message : "Add item failed");
      }
    });
  }

  document.querySelectorAll(".gallerynft-update-item").forEach((button) => {
    button.addEventListener("click", async () => {
      const editor = button.closest("[data-gallerynft-editor]");
      const item = button.closest("[data-item-key]");
      if (!editor || !item) return;
      try {
        button.disabled = true;
        setStatus("Updating item fields...");
        const contract = await galleryContractAt(editor.dataset.contract);
        const tx = await contract.updateItemFields(
          editor.dataset.tokenId,
          item.dataset.itemKey,
          item.querySelector(".gallerynft-edit-order").value || "0",
          item.querySelector(".gallerynft-edit-label").value,
          item.querySelector(".gallerynft-edit-note").value
        );
        await tx.wait();
        await clearPluginCache();
        setStatus("Item fields updated. Cache cleared; reload to confirm.");
      } catch (error) {
        setStatus(error && error.message ? error.message : "Update item failed");
      } finally {
        button.disabled = false;
      }
    });
  });

  document.querySelectorAll(".gallerynft-remove-item").forEach((button) => {
    button.addEventListener("click", async () => {
      const editor = button.closest("[data-gallerynft-editor]");
      const item = button.closest("[data-item-key]");
      if (!editor || !item) return;
      if (!window.confirm("Remove this item from the on-chain gallery?")) return;
      try {
        button.disabled = true;
        setStatus("Removing item...");
        const contract = await galleryContractAt(editor.dataset.contract);
        const tx = await contract.removeItem(editor.dataset.tokenId, item.dataset.itemKey);
        await tx.wait();
        await clearPluginCache();
        item.classList.add("is-removed");
        setStatus("Item removed. Cache cleared; reload to confirm.");
      } catch (error) {
        setStatus(error && error.message ? error.message : "Remove item failed");
      } finally {
        button.disabled = false;
      }
    });
  });

  document.querySelectorAll(".gallerynft-notify-metadata").forEach((button) => {
    button.addEventListener("click", async () => {
      const editor = button.closest("[data-gallerynft-editor]");
      if (!editor) return;
      try {
        button.disabled = true;
        setStatus("Asking marketplaces to refresh this Gallery...");
        const contract = await galleryContractAt(editor.dataset.contract);
        const tx = await contract.notifyMetadataUpdate(editor.dataset.tokenId);
        await tx.wait();
        setStatus("Marketplace refresh request sent.");
      } catch (error) {
        setStatus(error && error.message ? error.message : "Marketplace refresh request failed");
      } finally {
        button.disabled = false;
      }
    });
  });
})();
